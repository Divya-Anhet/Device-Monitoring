<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PolicyProfile extends Model
{
    protected $fillable = [
        'name',
        'platform',
        'settings',
        'version',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'version' => 'integer',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(PolicyAssignment::class);
    }

    public function statuses(): HasMany
    {
        return $this->hasMany(DevicePolicyStatus::class);
    }

    /**
     * Resolve the most specific effective policy profile for a device
     * (priority: device > employee > location > zone).
     */
    public static function effectiveForDevice(Device $device): ?array
    {
        $targets = [
            ['device', $device->id],
        ];
        if ($device->employee_id) {
            $targets[] = ['employee', $device->employee_id];
        }
        if ($device->location_id) {
            $targets[] = ['location', $device->location_id];
        }
        if ($device->zone_id) {
            $targets[] = ['zone', $device->zone_id];
        }

        foreach ($targets as [$type, $id]) {
            $assignment = PolicyAssignment::with('profile')
                ->where('target_type', $type)
                ->where('target_id', $id)
                ->whereHas('profile', fn ($q) => $q->where('platform', $device->platform))
                ->latest('id')
                ->first();

            if ($assignment && $assignment->profile) {
                $p = $assignment->profile;

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'version' => $p->version,
                    'settings' => $p->settings ?? [],
                ];
            }
        }

        return null;
    }
}
