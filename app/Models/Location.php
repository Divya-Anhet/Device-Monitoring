<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Location extends Model
{
    protected $fillable = ['zone_id', 'name'];

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }
}
