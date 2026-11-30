<?php

namespace App\Models;

use Database\Factories\DeviceActivityFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceActivity extends Model
{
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
}
