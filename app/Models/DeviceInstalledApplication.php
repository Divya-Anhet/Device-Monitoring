<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationDeviceScope;
use Database\Factories\DeviceInstalledApplicationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceInstalledApplication extends Model
{
    use HasOrganizationDeviceScope;

    /** @use HasFactory<DeviceInstalledApplicationFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'device_id',
        'name',
        'version',
        'publisher',
        'installed_at',
        'size',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'installed_at' => 'date',
            'kiosk_identity' => 'array',
        ];
    }

    /**
     * Get the device where this application is installed.
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
