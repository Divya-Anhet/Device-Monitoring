<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationDeviceScope;
use Illuminate\Database\Eloquent\Model;

class DeviceSupportConsent extends Model
{
    use HasOrganizationDeviceScope;

    public const VERSION = 1;

    public $timestamps = false;

    protected $fillable = ['device_id', 'employee_id', 'assignment_id', 'version', 'accepted_at'];

    protected $casts = ['accepted_at' => 'datetime'];

    private static function assignmentScope(Device $device): array
    {
        return [
            'device_id' => $device->id,
            'employee_id' => $device->employee_id,
            'assignment_id' => $device->assignments()->whereNull('ended_at')->value('id') ?? 0,
            'version' => self::VERSION,
        ];
    }

    public static function currentFor(Device $device): ?self
    {
        return $device->employee_id ? self::query()->where(self::assignmentScope($device))->first() : null;
    }

    public static function acceptFor(Device $device): self
    {
        return self::firstOrCreate(self::assignmentScope($device), ['accepted_at' => now()]);
    }
}
