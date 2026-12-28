<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationDeviceScope;
use Database\Factories\DeviceActivityFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class DeviceActivity extends Model
{
    use HasOrganizationDeviceScope;

    /** @use HasFactory<DeviceActivityFactory> */
    use HasFactory;

    protected $fillable = [
        'device_id',
        'client_event_id',
        'type',
        'windows_username',
        'app_name',
        'process_name',
        'window_title',
        'started_at',
        'ended_at',
        'duration_seconds',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'duration_seconds' => 'integer',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function usageEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'usage_employee_id');
    }

    /**
     * Exclude noisy Windows system/lock/shell processes from focus reports.
     */
    public function scopeExcludeSystemProcesses(Builder $query): Builder
    {
        $ignored = config('monitoring.ignored_system_processes', []);
        if (empty($ignored)) {
            return $query;
        }

        $excludedLower = [];
        foreach ($ignored as $proc) {
            $lower = strtolower(trim($proc));
            $excludedLower[] = $lower;
            // Also match historical malformed double-.exe rows (e.g. LockApp.exe.exe)
            $excludedLower[] = $lower . '.exe';
            $base = preg_replace('/\.exe$/i', '', $lower);
            if ($base !== '') {
                $excludedLower[] = $base;
            }
        }
        $excludedLower = array_values(array_unique($excludedLower));

        return $query
            ->where(function (Builder $q) use ($excludedLower) {
                $q->whereNull('process_name')
                  ->orWhereNotIn(DB::raw('LOWER(process_name)'), $excludedLower);
            })
            ->where(function (Builder $q) use ($excludedLower) {
                $q->whereNull('app_name')
                  ->orWhereNotIn(DB::raw('LOWER(app_name)'), $excludedLower);
            });
    }

    /**
     * Normalize process_name for display (collapses malformed repeated .exe suffixes on Windows).
     */
    public static function formatProcessName(?string $processName, ?string $platform = null): string
    {
        if (blank($processName)) {
            return '-';
        }

        $trimmed = trim($processName);
        if ($platform !== 'android' && preg_match('/(\.exe){2,}$/i', $trimmed)) {
            return (string) preg_replace('/(\.exe)+$/i', '.exe', $trimmed);
        }

        return $trimmed;
    }

    /**
     * Format duration seconds as HH:MM:SS, or "-" when null.
     */
    public static function formatDurationHms(?int $seconds): string
    {
        if ($seconds === null) {
            return '-';
        }

        $seconds = max(0, $seconds);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
    }
}
