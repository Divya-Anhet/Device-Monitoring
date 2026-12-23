<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmmPolicyVersion extends Model
{
    protected $fillable = [
        'emm_policy_id',
        'version',
        'settings',
        'unsupported_features',
        'published_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'settings' => 'array',
            'unsupported_features' => 'array',
            'published_at' => 'datetime',
        ];
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(EmmPolicy::class, 'emm_policy_id');
    }
}
