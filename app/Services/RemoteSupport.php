<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceSupportConsent;
use App\Models\RemoteSupportSession;
use Illuminate\Database\Eloquent\Builder;

class RemoteSupport
{
    public static function enabled(): bool
    {
        return (bool) config('monitoring.remote_support.enabled', false);
    }

    public static function unavailableReason(Device $device): ?string
    {
        return match (true) {
            ! self::enabled() => 'RustDesk support is disabled on this server.',
            ! $device->isEnrolled() || ! $device->employee_id => 'Enroll and assign the device first.',
            ! $device->rustdesk_peer_id => 'Register the device’s RustDesk ID first.',
            ! $device->isOnline() => 'The device is offline.',
            $device->admin_locked || $device->locked_state => 'Unlock the device before requesting support.',
            ($device->capabilities['remote_control'] ?? false) !== true => 'The device has not reported RustDesk readiness.',
            $device->platform === 'android' && ! DeviceSupportConsent::currentFor($device) => 'The employee must accept the remote support notice.',
            default => null,
        };
    }

    public static function scope(Device $device): string
    {
        $assignment = $device->assignments()->whereNull('ended_at')->value('id');

        return hash('sha256', implode(':', [
            $device->id, $device->api_token_hash, $device->employee_id, $assignment, $device->rustdesk_peer_id,
        ]));
    }

    public static function open(Device $device): Builder
    {
        return RemoteSupportSession::where('device_id', $device->id)
            ->whereIn('status', RemoteSupportSession::OPEN)
            ->where('expires_at', '>', now())
            ->where('scope', self::scope($device));
    }

    public static function invitation(Device $device): ?array
    {
        if (self::unavailableReason($device)) {
            return null;
        }

        $session = self::open($device)->where('status', 'requested')->with('requester')->first();
        if (! $session) {
            return null;
        }

        return [
            'id' => $session->id,
            'requested_by_name' => $session->requester?->name ?? 'Administrator',
            'seconds_remaining' => max(0, $session->expires_at->timestamp - now()->timestamp),
        ];
    }

    public static function audit(string $action, RemoteSupportSession $session): void
    {
        AuditLogger::log('remote_support.'.$action, $session, [
            'device_id' => $session->device_id,
            'requested_by' => $session->requested_by,
        ]);
    }
}
