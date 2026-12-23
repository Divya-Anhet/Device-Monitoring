<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmmCommand extends Model
{
    protected $fillable = [
        'emm_device_id',
        'command_type',
        'payload',
        'status',
        'error_reason',
        'external_command_id',
        'retry_count',
        'issued_by',
        'executed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'retry_count' => 'integer',
            'executed_at' => 'datetime',
        ];
    }

    public function emmDevice(): BelongsTo
    {
        return $this->belongsTo(EmmDevice::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }
}
