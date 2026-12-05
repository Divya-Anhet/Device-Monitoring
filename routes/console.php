<?php

use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\DeviceStatusLog;
use App\Models\ScreenSession;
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
    $timedOutCount = 0;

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

                $offlineDetected++;
            }
        }
    }

    $this->info("Detected and recorded {$offlineDetected} offline devices.");
})->purpose('Detect enrolled devices transitioning to offline status');

Artisan::command('monitoring:maintain-screen-sessions', function () {
    $consentTimeout = (int) config('monitoring.screen_view.consent_timeout', 30);
    $maxDuration = (int) config('monitoring.screen_view.max_duration', 900);
    $staleSeconds = (int) config('monitoring.screen_view.frame_stale_seconds', 15);
    $now = now();
    $closedCount = 0;

    // 1. Expire requested sessions past consent_timeout
    $expiredRequests = ScreenSession::with(['device', 'requester'])
        ->where('status', 'requested')
        ->where('requested_at', '<', $now->copy()->subSeconds($consentTimeout))
        ->get();

    foreach ($expiredRequests as $session) {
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

    // 3. End active sessions with stale frames past frame_stale_seconds (after initial grace)
    $staleThreshold = $now->copy()->subSeconds($staleSeconds);
    $staleSessions = ScreenSession::with(['device', 'requester'])
        ->where('status', 'active')
        ->where(function ($q) use ($staleThreshold) {
            $q->where(function ($q1) use ($staleThreshold) {
                $q1->whereNotNull('last_frame_at')->where('last_frame_at', '<', $staleThreshold);
            })->orWhere(function ($q2) use ($staleThreshold) {
                $q2->whereNull('last_frame_at')
                    ->whereNotNull('started_at')
                    ->where('started_at', '<', $staleThreshold);
            });
        })
        ->get();

    foreach ($staleSessions as $session) {
        $session->closeSession('ended', 'device_offline');
        AuditLogger::log('screen.end', $session, [
            'device_id' => $session->device_id,
            'device_uid' => $session->device?->device_uid,
            'reason' => 'device_offline',
            'admin_name' => $session->requester?->name,
        ]);
        $closedCount++;
    }

    $this->info("Maintained {$closedCount} screen sessions.");
})->purpose('Expire timed-out screen view requests and close stale or over-limit active sessions');

Schedule::command('monitoring:timeout-commands')->everyMinute();
Schedule::command('monitoring:detect-offline-devices')->everyMinute();
Schedule::command('monitoring:maintain-screen-sessions')->everyTenSeconds();
