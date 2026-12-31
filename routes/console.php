<?php

use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\DeviceStatusLog;
use App\Models\ScreenSession;
use App\Models\SecurityAlert;
use App\Services\AuditLogger;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Console & Scheduled Maintenance Commands
|--------------------------------------------------------------------------
*/

Artisan::command('monitoring:timeout-commands', function () {
    $timedOutCount = DeviceCommand::whereIn('status', ['pending', 'sent'])
        ->whereNotNull('expires_at')
        ->where('expires_at', '<=', now())
        ->update([
            'status' => 'failed',
            'result_message' => 'expired',
            'completed_at' => now(),
        ]);

    foreach (['windows', 'android'] as $platform) {
        $timeoutSeconds = (int) config(
            "monitoring.platform.{$platform}.command_timeout_seconds",
            config('monitoring.command_timeout_seconds', 120)
        );
        $threshold = now()->subSeconds($timeoutSeconds);

        $timedOutCount += DeviceCommand::whereIn('status', ['pending', 'sent'])
            ->where('created_at', '<', $threshold)
            ->whereHas('device', fn ($q) => $q->where('platform', $platform))
            ->update([
                'status' => 'failed',
                'result_message' => 'timeout',
                'completed_at' => now(),
            ]);
    }

    $this->info("Timed out {$timedOutCount} stale commands.");
})->purpose('Mark stale pending and sent commands as timed out');

Artisan::command('monitoring:detect-offline-devices', function () {
    $offlineDetected = 0;

    foreach (['windows', 'android'] as $platform) {
        $offlineSeconds = (int) config(
            "monitoring.platform.{$platform}.offline_after_seconds",
            config('monitoring.offline_after_seconds', 60)
        );
        $threshold = now()->subSeconds($offlineSeconds);

        // Find enrolled devices whose last_seen_at is older than the platform threshold
        $devices = Device::where('platform', $platform)
            ->where('status', 'enrolled')
            ->whereNull('uninstalled_at')
            ->where(function ($q) use ($threshold) {
                $q->whereNull('last_seen_at')
                    ->orWhere('last_seen_at', '<', $threshold);
            })
            ->get();

        foreach ($devices as $device) {
            $lastLog = DeviceStatusLog::where('device_id', $device->id)
                ->latest('changed_at')
                ->first();

            // If the last status log is not offline (or does not exist), record offline
            if (! $lastLog || $lastLog->status !== 'offline') {
                DeviceStatusLog::create([
                    'device_id' => $device->id,
                    'status' => 'offline',
                    'changed_at' => now(),
                ]);

                AuditLogger::log('device_offline', $device, [
                    'device_uid' => $device->device_uid,
                    'name' => $device->name,
                    'last_seen_at' => $device->last_seen_at?->toIso8601String(),
                ]);

                SecurityAlert::raiseOnce(
                    $device,
                    'unexpected_offline',
                    "Device [{$device->device_uid}] stopped sending heartbeats unexpectedly.",
                    'medium',
                    ['last_seen_at' => $device->last_seen_at?->toIso8601String()]
                );

                $offlineDetected++;
            }
        }
    }

    $longOfflineHours = max(1, (int) config('monitoring.long_offline_hours', 24));
    $prolongedThreshold = now()->subHours($longOfflineHours);
    $prolongedDevices = Device::where('status', 'enrolled')
        ->whereNull('uninstalled_at')
        ->whereNotNull('last_seen_at')
        ->where('last_seen_at', '<', $prolongedThreshold)
        ->get();

    foreach ($prolongedDevices as $device) {
        SecurityAlert::raiseOnce(
            $device,
            'prolonged_offline',
            "Device [{$device->device_uid}] has been offline for over {$longOfflineHours} hours.",
            'high',
            ['last_seen_at' => $device->last_seen_at?->toIso8601String(), 'threshold_hours' => $longOfflineHours]
        );
    }

    $this->info("Detected and recorded {$offlineDetected} offline devices.");
})->purpose('Detect enrolled devices transitioning to offline status');

Artisan::command('monitoring:maintain-screen-sessions', function () {
    $consentTimeout = ScreenSession::consentTimeoutFor('windows');
    $maxDuration = (int) config('monitoring.screen_view.max_duration', 900);
    $now = now();
    $closedCount = 0;

    // 1. Expire requested sessions past consent_timeout
    $expiredRequests = ScreenSession::with(['device', 'requester'])
        ->where('status', 'requested')
        ->where('requested_at', '<', $now->copy()->subSeconds($consentTimeout))
        ->get();

    foreach ($expiredRequests as $session) {
        if ($session->approvalSecondsRemaining($session->device?->platform) !== 0) {
            continue;
        }

        $session->closeSession('expired', 'timeout');
        AuditLogger::log('screen.end', $session, [
            'device_id' => $session->device_id,
            'device_uid' => $session->device?->device_uid,
            'reason' => 'timeout',
            'admin_name' => $session->requester?->name,
        ]);
        $closedCount++;
    }

    // 2. End active sessions exceeding max_duration
    $overMax = ScreenSession::with(['device', 'requester'])
        ->where('status', 'active')
        ->whereNotNull('started_at')
        ->where('started_at', '<', $now->copy()->subSeconds($maxDuration))
        ->get();

    foreach ($overMax as $session) {
        $session->closeSession('ended', 'max_duration');
        AuditLogger::log('screen.end', $session, [
            'device_id' => $session->device_id,
            'device_uid' => $session->device?->device_uid,
            'reason' => 'max_duration',
            'admin_name' => $session->requester?->name,
        ]);
        $closedCount++;
    }

    // 3. End stalled Android capture or sessions whose devices are offline.
    $activeSessions = ScreenSession::with(['device', 'requester'])
        ->where('status', 'active')
        ->get();

    foreach ($activeSessions as $session) {
        $device = $session->device;
        if (! $device || ! $device->isEnrolled()) {
            $session->closeSession('ended', 'device_offline');
            AuditLogger::log('screen.end', $session, [
                'device_id' => $session->device_id,
                'device_uid' => $device?->device_uid,
                'reason' => 'device_offline',
                'admin_name' => $session->requester?->name,
            ]);
            $closedCount++;
            continue;
        }

        $platform = $device->platform ?: 'windows';
        if ($platform === 'android') {
            $frameCutoff = $now->copy()->subSeconds(max(
                (int) config('monitoring.screen_view.frame_stale_seconds', 15),
                (int) ceil(ScreenSession::frameIntervalMs('android') / 1000) * 3
            ));
            $lastFrame = $session->last_frame_at ?? $session->started_at;
            if ($lastFrame?->lt($frameCutoff)) {
                $closedCount += \Illuminate\Support\Facades\DB::transaction(function () use ($session, $frameCutoff) {
                    $locked = ScreenSession::lockForUpdate()->find($session->id);
                    if ($locked?->status !== 'active' || ! ($locked->last_frame_at ?? $locked->started_at)?->lt($frameCutoff)) {
                        return 0;
                    }
                    $locked->closeSession('ended', 'frame_stream_lost');
                    AuditLogger::log('screen.end', $locked, [
                        'device_id' => $locked->device_id,
                        'reason' => 'frame_stream_lost',
                    ]);

                    return 1;
                });
                continue;
            }
        }
        $offlineSeconds = (int) config(
            "monitoring.platform.{$platform}.offline_after_seconds",
            config('monitoring.offline_after_seconds', 60)
        );
        $offlineThreshold = $now->copy()->subSeconds($offlineSeconds);

        // Fresh heartbeat (device.last_seen_at), fresh frame (last_frame_at), or session just started = alive
        $livenessPoints = array_filter([
            $device->last_seen_at,
            $session->last_frame_at,
            $session->started_at,
        ]);

        $latestLiveness = null;
        foreach ($livenessPoints as $point) {
            if (! $latestLiveness || $point->greaterThan($latestLiveness)) {
                $latestLiveness = $point;
            }
        }

        if (! $latestLiveness || $latestLiveness->lessThan($offlineThreshold)) {
            $session->closeSession('ended', 'device_offline');
            AuditLogger::log('screen.end', $session, [
                'device_id' => $session->device_id,
                'device_uid' => $device->device_uid,
                'reason' => 'device_offline',
                'admin_name' => $session->requester?->name,
            ]);
            $closedCount++;
            continue;
        }

        if ($platform === 'windows') {
            $frameCutoff = $now->copy()->subSeconds(max(40, (int) ceil(ScreenSession::frameIntervalMs('windows') / 1000) * 3));
            if (($session->last_frame_at ?? $session->started_at)?->lt($frameCutoff)) {
                $closedCount += \Illuminate\Support\Facades\DB::transaction(function () use ($session, $frameCutoff) {
                    $current = ScreenSession::lockForUpdate()->find($session->id);
                    if ($current?->status !== 'active' || ! ($current->last_frame_at ?? $current->started_at)?->lt($frameCutoff)) {
                        return 0;
                    }
                    $reason = $current->last_frame_at ? 'frame_stream_lost' : 'first_frame_timeout';
                    $current->closeSession('failed', $reason);
                    AuditLogger::log('screen.end', $current, [
                        'device_id' => $current->device_id,
                        'reason' => $reason,
                    ]);

                    return 1;
                });
            }
        }
    }

    $this->info("Maintained {$closedCount} screen sessions.");
})->purpose('Expire timed-out screen view requests and close stale or over-limit active sessions');

Artisan::command('monitoring:prune-locations', function () {
    $days = max(1, (int) config('monitoring.location.retention_days', 30));
    $deleted = \App\Models\DeviceLocation::where('recorded_at', '<', now()->subDays($days))->delete();
    $this->info("Pruned {$deleted} device location points older than {$days} day(s).");
})->purpose('Prune old device location points past configured retention');

Schedule::command('monitoring:timeout-commands')->everyMinute();
Schedule::command('monitoring:prune-locations')->daily();
Schedule::command('monitoring:detect-offline-devices')->everyMinute();
Schedule::command('monitoring:maintain-screen-sessions')->everyTenSeconds();
