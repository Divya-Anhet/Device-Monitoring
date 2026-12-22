<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PolicyAssignment extends Model
{
    protected $fillable = [
        'policy_profile_id',
        'target_type',
        'target_id',
        'assigned_by',
    ];

    public function profile(): BelongsTo
    {
        return $this->belongsTo(PolicyProfile::class, 'policy_profile_id');
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
