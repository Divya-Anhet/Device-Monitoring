<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationDeviceScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DevicePolicyStatus extends Model
{
    use HasOrganizationDeviceScope;

    protected $fillable = [
        'device_id',
        'policy_profile_id',
        'applied_version',
        'status',
        'setting_results',
        'reported_at',
    ];

    protected function casts(): array
    {
        return [
            'applied_version' => 'integer',
            'setting_results' => 'array',
            'reported_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(PolicyProfile::class, 'policy_profile_id');
    }
}
