<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmmPolicyAssignment extends Model
{
    protected $fillable = [
        'emm_policy_id',
        'emm_policy_version_id',
        'target_type',
        'emm_device_id',
        'external_group_id',
        'group_name',
        'compliance_status',
        'error_reason',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'last_synced_at' => 'datetime',
        ];
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(EmmPolicy::class, 'emm_policy_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(EmmPolicyVersion::class, 'emm_policy_version_id');
    }

    public function emmDevice(): BelongsTo
    {
        return $this->belongsTo(EmmDevice::class);
    }
}
