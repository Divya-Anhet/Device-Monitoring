<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationDeviceScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmmDevice extends Model
{
    use HasOrganizationDeviceScope;

    protected $fillable = [
        'device_id',
        'provider',
        'external_device_id',
        'device_name',
        'serial_number',
        'model',
        'os_version',
        'enrollment_mode',
        'status',
        'last_synced_at',
        'raw_metadata',
    ];

    protected function casts(): array
    {
        return [
            'last_synced_at' => 'datetime',
            'raw_metadata' => 'array',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(EmmPolicyAssignment::class);
    }

    public function commands(): HasMany
    {
        return $this->hasMany(EmmCommand::class);
    }
}
