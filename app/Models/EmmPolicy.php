<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmmPolicy extends Model
{
    protected $fillable = [
        'name',
        'description',
        'provider',
        'external_profile_id',
        'current_version',
        'is_published',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'current_version' => 'integer',
            'is_published' => 'boolean',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(EmmPolicyVersion::class)->orderByDesc('version');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(EmmPolicyAssignment::class);
    }
}
