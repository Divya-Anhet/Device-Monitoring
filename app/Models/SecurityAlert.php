<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationDeviceScope;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SecurityAlert extends Model
{
    use HasOrganizationDeviceScope;

    use HasFactory;

    public const TYPE_LABELS = [
        'unexpected_offline' => 'Unexpected Heartbeat Stop',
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
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'detected_at' => 'datetime',
            'acknowledged_at' => 'datetime',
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

    public static function raiseOnce(Device $device, string $type, string $message, string $severity = 'high', array $meta = []): ?self
    {
        $exists = self::where('device_id', $device->id)
            ->where('alert_type', $type)
            ->whereNull('acknowledged_at')
            ->exists();

        if ($exists) {
            return null;
        }

        $alert = self::create([
            'device_id' => $device->id,
            'alert_type' => $type,
            'severity' => $severity,
            'message' => $message,
            'meta' => $meta,
            'detected_at' => now(),
        ]);

        AuditLogger::log('tamper.alert', $device, [
            'alert_id' => $alert->id,
            'alert_type' => $type,
            'severity' => $severity,
            'message' => $message,
        ]);

        return $alert;
    }
}
