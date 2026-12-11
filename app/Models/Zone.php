<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Zone extends Model
{
    protected $fillable = ['name'];

    public function locations(): HasMany
    {
        return $this->hasMany(Location::class)->orderBy('name');
    }
}
