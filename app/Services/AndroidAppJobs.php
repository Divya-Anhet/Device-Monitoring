<?php

namespace App\Services;

use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\ManagedApp;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AndroidAppJobs
{
    public const TYPE = 'android_app_action';

    // Matches the streaming download cap in Android Agent Api.downloadEnterpriseApp.
    public const MAX_INSTALL_APK_BYTES = 100 * AndroidApkUploadLimits::MIB;

    public function __construct(private AndroidPolicySync $policies) {}

    public function enqueue(AndroidManagementEnrollment $enrollment, ManagedApp $app, string $action, int $author): DeviceCommand
    {
        abort_unless($app->organization_id === $enrollment->organization_id
            && $app->apk_path && ! ApprovedAndroidApk::protectedPackage($app->package_id), 404);
        abort_unless($this->policies->supports($enrollment) && $enrollment->device?->isEnrolled(), 422);
        abort_unless($this->signerTrusted($app), 422, 'APK signer approval is no longer valid.');
        $this->checkPolicy($enrollment, $app, $action);
        if ($action === 'install') {
            $disk = Storage::disk('local');
            if ($disk->exists($app->apk_path) && ($size = $disk->size($app->apk_path)) > self::MAX_INSTALL_APK_BYTES) {
                throw ValidationException::withMessages(['action' => 'This catalog APK is '.AndroidApkUploadLimits::describeBytes($size)
                    .'. Current Android Agents can remotely install APKs up to '.AndroidApkUploadLimits::describeBytes(self::MAX_INSTALL_APK_BYTES).'.']);
            }
        }
        $this->expire($enrollment->device_id);
        $active = $this->commands($enrollment->device_id)->whereIn('status', ['pending', 'sent'])
            ->where('payload->package_id', $app->package_id)->first();
        if ($active) {
            abort_unless($active->payload['app_id'] === $app->id && $active->payload['action'] === $action, 409);

            return $active;
        }

        $command = DeviceCommand::create([
            'device_id' => $enrollment->device_id, 'type' => self::TYPE, 'issued_by' => $author,
            'status' => 'pending', 'expires_at' => now()->addDay(),
            'payload' => ['app_id' => $app->id, 'action' => $action, 'package_id' => $app->package_id],
        ]);
        AuditLogger::log('android_app.queued', $command, [
            'organization_id' => $enrollment->organization_id, 'device_id' => $enrollment->device_id, 'action' => $action,
        ]);

        return $command;
    }

    public function poll(Device $device): ?array
    {
        return $this->policies->withDevice($device, function (AndroidManagementEnrollment $enrollment) {
            $this->expire($enrollment->device_id);
            if ($this->commands($enrollment->device_id)->where('status', 'sent')->exists()) {
                return null;
            }
            $command = $this->commands($enrollment->device_id)->where('status', 'pending')->oldest('id')->first();
            if (! $command) {
                return null;
            }
            $app = $this->app($enrollment, $command);
            $action = $command->payload['action'];
            if (! $this->signerTrusted($app) || ! $this->policyAllows($enrollment, $app, $action)) {
                $command->update(['status' => 'failed', 'result_message' => 'approval_or_policy_changed', 'completed_at' => now()]);

                return null;
            }
            $command->update(['status' => 'sent', 'sent_at' => now()]);

            return [
                'id' => $command->id, 'action' => $action, 'package_id' => $app->package_id,
                'version_code' => (int) $app->version_code, 'sha256' => $app->sha256, 'signer_sha256' => $app->signer_sha256,
                'download_path' => $action === 'install' ? "/android-apps/{$command->id}/download" : null,
            ];
        });
    }

    public function download(Device $device, int $id): BinaryFileResponse
    {
        return $this->policies->withDevice($device, function (AndroidManagementEnrollment $enrollment) use ($id) {
            $command = $this->commands($enrollment->device_id)->findOrFail($id);
            abort_unless($command->status === 'sent' && $command->payload['action'] === 'install'
                && $command->expires_at?->isFuture() && $command->sent_at?->gt(now()->subMinutes(3)), 404);
            $app = $this->app($enrollment, $command);
            $this->checkPolicy($enrollment, $app, 'install');
            abort_unless($app->apk_path && $this->signerTrusted($app), 403);
            $disk = Storage::disk('local');
            abort_unless($disk->exists($app->apk_path), 404);

            return response()->download($disk->path($app->apk_path), 'approved.apk', [
                'Content-Type' => 'application/vnd.android.package-archive', 'Cache-Control' => 'no-store, private',
            ]);
        });
    }

    public function result(Device $device, int $id, array $data): void
    {
        $this->policies->withDevice($device, function (AndroidManagementEnrollment $enrollment) use ($id, $data) {
            $this->expire($enrollment->device_id);
            $command = $this->commands($enrollment->device_id)->findOrFail($id);
            $timedOut = $command->sent_at && $command->status === 'failed'
                && $command->result_message === 'expired_or_result_timeout';
            if ($command->completed_at && ! $timedOut) {
                return;
            }
            $newer = $this->commands($enrollment->device_id)->where('id', '>', $command->id)
                ->where('payload->package_id', $command->payload['package_id'])->exists();
            abort_if($newer || ($command->status !== 'sent' && ! $timedOut), 409, 'Command superseded.');
            abort_if($timedOut && $command->sent_at->lt(now()->subDays(7)), 409, 'Command reconciliation expired.');
            $app = $this->app($enrollment, $command);
            $verified = $data['reason'] === 'verified' && match ($command->payload['action']) {
                'install' => $data['installed'] && $data['signer_matches'] && (int) $data['version_code'] === (int) $app->version_code,
                'uninstall' => ! $data['installed'],
                'block' => $data['installed'] && $data['signer_matches'] && $data['suspended'] === true,
                'unblock' => $data['installed'] && $data['signer_matches'] && $data['suspended'] === false,
            };
            $command->update([
                'status' => $verified ? 'success' : 'failed', 'completed_at' => now(),
                'result_message' => json_encode($data, JSON_THROW_ON_ERROR),
            ]);
            AuditLogger::log('android_app.result', $command, [
                'organization_id' => $enrollment->organization_id, 'device_id' => $enrollment->device_id, 'applied' => $verified,
            ]);
        });
    }

    private function commands(int $device): \Illuminate\Database\Eloquent\Builder
    {
        return DeviceCommand::where('device_id', $device)->where('type', self::TYPE);
    }

    public function expire(int $device): void
    {
        $this->commands($device)->whereIn('status', ['pending', 'sent'])->where(function ($query) {
            $query->where('expires_at', '<=', now())->orWhere('sent_at', '<=', now()->subMinutes(3));
        })->update(['status' => 'failed', 'result_message' => 'expired_or_result_timeout', 'completed_at' => now()]);
    }

    private function app(AndroidManagementEnrollment $enrollment, DeviceCommand $command): ManagedApp
    {
        return ManagedApp::where('organization_id', $enrollment->organization_id)
            ->findOrFail($command->payload['app_id']);
    }

    private function signerTrusted(ManagedApp $app): bool
    {
        return AndroidSignerTrust::trusted($app->organization_id, $app->signer_sha256);
    }

    private function checkPolicy(AndroidManagementEnrollment $enrollment, ManagedApp $app, string $action): void
    {
        abort_unless($this->policyAllows($enrollment, $app, $action), 409, 'Active policy conflicts with this action.');
    }

    private function policyAllows(AndroidManagementEnrollment $enrollment, ManagedApp $app, string $action): bool
    {
        $version = $this->policies->version($enrollment);
        $settings = $version ? json_decode($version->settings, true, flags: JSON_THROW_ON_ERROR) : [];
        $selected = in_array($app->package_id, $settings['app_packages'] ?? [], true);
        $mode = $settings['app_mode'] ?? 'none';
        $denied = (in_array($mode, ['allowlist', 'strict_allowlist'], true) && ! $selected) || ($mode === 'blocklist' && $selected);

        if (in_array($action, ['block', 'uninstall'], true) && ($settings['kiosk']['mode'] ?? 'off') !== 'off'
            && in_array($app->package_id, $settings['kiosk']['packages'], true)) {
            return false;
        }

        return match ($action) {
            'install' => ! ($settings['restrict_app_install'] ?? false) && ! $denied,
            'uninstall' => ! ($settings['restrict_app_uninstall'] ?? false),
            'block' => $mode === 'none' || $denied,
            'unblock' => ! $denied,
        };
    }
}

