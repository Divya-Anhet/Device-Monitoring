<?php

namespace App\Models;

use App\Models\Scopes\OrganizationDeviceScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PolicyAssignment extends Model
{
    public const TARGET_COLUMNS = [
        'device' => 'id',
        'employee' => 'employee_id',
        'zone' => 'zone_id',
        'location' => 'location_id',
    ];

    public static function forHiddenDevices(int $adminId): Builder
    {
        $hidden = OrganizationDeviceScope::hiddenDeviceIds($adminId);

        return static::query()->where(function ($query) use ($hidden) {
            foreach (self::TARGET_COLUMNS as $type => $column) {
                $query->orWhere(fn ($target) => $target->where('target_type', $type)
                    ->whereIn('target_id', Device::withoutGlobalScope(OrganizationDeviceScope::class)
                        ->whereIn('devices.id', clone $hidden)
                        ->where('devices.platform', PolicyProfile::query()
                            ->select('platform')->whereColumn('policy_profiles.id', 'policy_assignments.policy_profile_id'))
                        ->whereNotNull('devices.'.$column)
                        ->select('devices.'.$column)));
            }
        });
    }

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
