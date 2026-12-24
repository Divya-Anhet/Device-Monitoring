<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationDeviceScope;
use Database\Factories\DeviceStatusLogFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceStatusLog extends Model
{
    use HasOrganizationDeviceScope;

    /** @use HasFactory<DeviceStatusLogFactory> */
    use HasFactory;

    protected $fillable = [
        'device_id',
        'status',
        'changed_at',
    ];

    protected function casts(): array
    {
        return [
            'changed_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
