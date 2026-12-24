<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationDeviceScope;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class SecurityAlert extends Model
{
    use HasOrganizationDeviceScope;

    use HasFactory;

    public const TYPE_LABELS = [
        'unexpected_offline' => 'Unexpected Heartbeat Stop',
        'prolonged_offline' => 'Prolonged Offline Outage',
        'agent_uninstalled' => 'Agent-reported uninstall or deactivation',
        'service_tamper' => 'Agent Service Stopped / Removed',
        'extension_stopped' => 'Browser Extension Stopped Reporting',
        'policy_drift' => 'Tamper Protection Policy Drift',
    ];

    protected $fillable = [
        'device_id',
        'alert_type',
        'severity',
        'message',
        'meta',
        'detected_at',
        'acknowledged_at',
        'acknowledged_by',
        'incident_open',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'detected_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'incident_open' => 'boolean',
            'resolved_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public static function resolveIncidents(Device $device, array $types): void
    {
        self::where('device_id', $device->id)->whereIn('alert_type', $types)->where('incident_open', true)
            ->update(['incident_open' => null, 'resolved_at' => now()]);
    }

    public static function raiseOnce(Device $device, string $type, string $message, string $severity = 'high', array $meta = []): ?self
    {
        return DB::transaction(function () use ($device, $type, $message, $severity, $meta) {
            $eligible = DB::table('devices')->where('id', $device->id);
            if (in_array($type, ['unexpected_offline', 'prolonged_offline'], true)) {
                $threshold = $type === 'prolonged_offline'
                    ? now()->subHours(max(1, (int) config('monitoring.long_offline_hours', 24)))
                    : now()->subSeconds((int) config("monitoring.platform.{$device->platform}.offline_after_seconds", config('monitoring.offline_after_seconds', 60)));
                $eligible->where('status', 'enrolled')->whereNull('uninstalled_at')
                    ->where(function ($query) use ($type, $threshold) {
                        $query->where('last_seen_at', '<', $threshold);
                        if ($type === 'unexpected_offline') {
                            $query->orWhereNull('last_seen_at');
                        }
                    });
            } elseif ($type === 'agent_uninstalled') {
                $eligible->whereNotNull('uninstalled_at');
            }

            // The eligibility check and unique incident claim are one write statement.
            // This avoids upgrading a deferred SQLite read transaction under contention.
            $now = now();
            $inserted = DB::table('security_alerts')->insertOrIgnoreUsing(
                ['device_id', 'alert_type', 'incident_open', 'severity', 'message', 'meta', 'detected_at', 'created_at', 'updated_at'],
                $eligible->select('id')->selectRaw('?, ?, ?, ?, ?, ?, ?, ?', [
                    $type, 1, $severity, $message, json_encode($meta, JSON_THROW_ON_ERROR), $now, $now, $now,
                ]),
            );
            if ($inserted !== 1) {
                return null;
            }

            $alert = self::where('device_id', $device->id)->where('alert_type', $type)->where('incident_open', true)->firstOrFail();
            AuditLogger::log('tamper.alert', $device, [
                'alert_id' => $alert->id, 'alert_type' => $type, 'severity' => $severity, 'message' => $message,
            ]);

            return $alert;
        }, 3);
    }
}
