<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationDeviceScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceConsent extends Model
{
    use HasOrganizationDeviceScope;

    use HasFactory;

    public const TYPES = [
        'monitoring' => 'Device Monitoring',
        'screen_view' => 'Screen Viewing',
        'remote_control' => 'Remote Control',
    ];

    protected $fillable = [
        'device_id',
        'employee_id',
        'consent_type',
        'version',
        'accepted_at',
        'ip',
        'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function isValid(?int $currentVersion = null): bool
    {
        $expected = $currentVersion ?? (int) config('monitoring.consent_version', 1);

        return $this->revoked_at === null && (int) $this->version === $expected;
    }
}
