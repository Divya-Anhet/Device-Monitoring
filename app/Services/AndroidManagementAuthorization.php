<?php

namespace App\Services;

use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AndroidManagementAuthorization
{
    public function organizations(?User $admin): Collection
    {
        if (! config('android_management.enabled') || ! $admin?->isSuperAdmin()) {
            return collect();
        }

        return $this->memberships($admin)
            ->join('android_management_organizations as organization', 'organization.id', '=', 'membership.organization_id')
            ->orderBy('organization.name')->get(['organization.id', 'organization.name']);
    }

    public function authorize(Device $device, User $admin, string $organization, string $source = 'dashboard'): AndroidManagementEnrollment
    {
        return DB::transaction(function () use ($device, $admin, $organization, $source) {
            $current = Device::lockForUpdate()->findOrFail($device->id);
            $this->assertMembership($admin, $organization);
            abort_unless($current->platform === 'android', 404);
            abort_if($current->isRevoked(), 409, 'Recover the revoked device before authorizing it.');
            $websiteOrganization = DB::table('website_managed_devices')->where('device_id', $current->id)->value('organization_id');
            abort_if($websiteOrganization !== null && $websiteOrganization !== $organization, 404);
            $management = AndroidManagementEnrollment::find($current->id);
            if ($management) {
                abort_unless($management->organization_id === $organization, 404);
                abort_if($management->state === 'revoked', 409, 'Use the explicit management recovery action.');
                if ($management->isStandardMonitoring()) {
                    abort_unless($source === 'dashboard', 409, 'Use the dashboard to authorize Fully Managed Android again.');
                    $management->update(['state' => 'authorized']);
                    $current->update(['enrollment_token_hash' => null, 'enrollment_token_expires_at' => null]);
                    AuditLogger::log('android_management.authorized', $current, [
                        'organization_id' => $organization,
                        'authorized_admin_id' => $admin->id,
                        'source' => $source,
                        'previous_state' => AndroidManagementEnrollment::STANDARD_MONITORING,
                    ]);
                }

                return $management;
            }

            $management = AndroidManagementEnrollment::create([
                'device_id' => $current->id,
                'organization_id' => $organization,
                'state' => 'authorized',
            ]);
            $current->update(['enrollment_token_hash' => null, 'enrollment_token_expires_at' => null]);
            AuditLogger::log('android_management.authorized', $current, [
                'organization_id' => $organization,
                'authorized_admin_id' => $admin->id,
                'source' => $source,
            ]);

            return $management;
        }, 3);
    }

    public function revoke(Device $device, User $admin): void
    {
        DB::transaction(function () use ($device, $admin) {
            $current = Device::lockForUpdate()->findOrFail($device->id);
            $management = $this->managedDevice($current, $admin);
            abort_if($management->isStandardMonitoring(), 409, 'This device already uses Standard Monitoring.');
            if ($management->state === 'revoked') {
                return;
            }
            $management->update([
                'state' => 'revoked',
                'ticket_hash' => null,
                'ticket_expires_at' => null,
                'ticket_issued_by' => null,
            ]);
            AuditLogger::log('android_management.revoked', $current, ['organization_id' => $management->organization_id]);
        }, 3);
    }

    public function reauthorize(Device $device, User $admin): void
    {
        DB::transaction(function () use ($device, $admin) {
            $current = Device::lockForUpdate()->findOrFail($device->id);
            $management = $this->managedDevice($current, $admin);
            abort_unless($management->state === 'revoked', 409, 'Only a revoked authorization can be recovered.');
            $management->update([
                'state' => 'authorized',
                'ticket_hash' => null,
                'ticket_expires_at' => null,
                'ticket_issued_by' => null,
                'reported_at' => null,
                'capabilities' => null,
            ]);
            if ($current->isRevoked()) {
                $current->update(['status' => 'pending']);
            }
            AuditLogger::log('android_management.reauthorized', $current, ['organization_id' => $management->organization_id]);
        }, 3);
    }

    public function standardMonitoringBlockReason(Device $device, AndroidManagementEnrollment $management): ?string
    {
        if ($device->isRevoked() || $device->admin_locked || $device->locked_state) {
            return 'A locked or revoked device cannot use this recovery action.';
        }
        if (! in_array($management->state, ['authorized', 'revoked'], true)
            || $management->identity_hash !== null || $management->reported_at !== null
            || data_get($management->capabilities, 'device_owner') || data_get($device->capabilities, 'device_owner')
            || data_get($management->capabilities, 'device_admin_active')) {
            return 'This action is limited to devices with no evidence of Fully Managed enrollment or Device Owner activation.';
        }
        if ($device->screenSessions()->whereIn('status', ['requested', 'active'])->exists()
            || $device->remoteSessions()->whereIn('status', \App\Models\RemoteSession::OPEN_STATUSES)->exists()) {
            return 'Close any screen-view or remote-control sessions before changing enrollment mode.';
        }
        if (DB::table('android_kiosk_recoveries')->where('device_id', $device->id)->whereNotNull('lease_issued_at')->exists()) {
            return 'A kiosk lease was issued for this device. Use the managed recovery workflow.';
        }

        return null;
    }

    public function returnToStandardMonitoring(Device $device, User $admin): string
    {
        return DB::transaction(function () use ($device, $admin) {
            $current = Device::lockForUpdate()->findOrFail($device->id);
            $management = $this->managedDevice($current, $admin);
            $reason = $this->standardMonitoringBlockReason($current, $management);
            abort_if($reason !== null, 409, $reason ?? '');

            $previousState = $management->state;
            $hadTicket = $management->ticket_hash !== null;
            $management->update([
                'state' => AndroidManagementEnrollment::STANDARD_MONITORING,
                'ticket_hash' => null,
                'ticket_expires_at' => null,
                'ticket_issued_by' => null,
            ]);
            $canceled = $current->commands()->whereIn('status', ['pending', 'sent'])->update([
                'status' => 'failed',
                'result_message' => 'standard_monitoring_recovery',
                'completed_at' => now(),
            ]);
            $code = $current->issueStandardEnrollmentCode();
            AuditLogger::log('android_management.returned_to_standard', $current, [
                'organization_id' => $management->organization_id,
                'device_uid' => $current->device_uid,
                'previous_state' => $previousState,
                'ticket_canceled' => $hadTicket,
                'canceled_commands' => $canceled,
            ]);

            return $code;
        }, 3);
    }

    private function managedDevice(Device $device, User $admin): AndroidManagementEnrollment
    {
        abort_unless($device->platform === 'android', 404);
        $management = AndroidManagementEnrollment::findOrFail($device->id);
        $this->assertMembership($admin, $management->organization_id);

        return $management;
    }

    private function assertMembership(User $admin, string $organization): void
    {
        abort_unless(config('android_management.enabled'), 404);
        abort_unless($admin->isSuperAdmin() && $this->memberships($admin)
            ->where('membership.organization_id', $organization)->lockForUpdate()->first(), 404);
    }

    private function memberships(User $admin): Builder
    {
        return DB::table('android_management_memberships as membership')->where('membership.user_id', $admin->id);
    }
}
