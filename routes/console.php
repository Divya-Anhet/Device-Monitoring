<?php

use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\DeviceStatusLog;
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
    $timeoutSeconds = (int) config('monitoring.command_timeout_seconds', 120);
    $threshold = now()->subSeconds($timeoutSeconds);

    $timedOutCount = DeviceCommand::whereIn('status', ['pending', 'sent'])
        ->where('created_at', '<', $threshold)
        ->update([
            'status' => 'failed',
            'result_message' => 'timeout',
            'completed_at' => now(),
        ]);

    $this->info("Timed out {$timedOutCount} stale commands.");
})->purpose('Mark stale pending and sent commands as timed out');

Artisan::command('monitoring:detect-offline-devices', function () {
    $offlineSeconds = (int) config('monitoring.offline_after_seconds', 60);
    $threshold = now()->subSeconds($offlineSeconds);

    // Find enrolled devices whose last_seen_at is older than offline_after_seconds
    $devices = Device::where('status', 'enrolled')
        ->where(function ($q) use ($threshold) {
            $q->whereNull('last_seen_at')
                ->orWhere('last_seen_at', '<', $threshold);
        })
        ->get();

    $offlineDetected = 0;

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

    $this->info("Detected and recorded {$offlineDetected} offline devices.");
})->purpose('Detect enrolled devices transitioning to offline status');

Schedule::command('monitoring:timeout-commands')->everyMinute();
Schedule::command('monitoring:detect-offline-devices')->everyMinute();
