<?php

namespace App\Models\Scopes;

use App\Models\Device;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\DB;

class OrganizationDeviceScope implements Scope
{
    public const REQUEST_ATTRIBUTE = 'organization_device_admin_id';

    public function apply(Builder $builder, Model $model): void
    {
        $adminId = request()->attributes->get(self::REQUEST_ATTRIBUTE);
        if ($adminId === null) {
            return;
        }

        $hiddenDevices = self::hiddenDeviceIds($adminId);
        if ($model instanceof Device) {
            $builder->whereNotIn($model->qualifyColumn('id'), $hiddenDevices);

            return;
        }

        $column = $model->qualifyColumn('device_id');
        $builder->where(fn (Builder $query) => $query->whereNull($column)->orWhereNotIn($column, $hiddenDevices));
    }

    public static function hiddenDeviceIds(int $adminId): \Illuminate\Database\Query\Builder
    {
        return DB::table('android_management_enrollments as enrollment')
            ->select('enrollment.device_id')
            ->whereNotExists(fn ($membership) => $membership
                ->selectRaw('1')
                ->from('android_management_memberships as membership')
                ->whereColumn('membership.organization_id', 'enrollment.organization_id')
                ->where('membership.user_id', $adminId))
            ->union(DB::table('website_managed_devices as binding')
                ->select('binding.device_id')
                ->whereNotExists(fn ($membership) => $membership->selectRaw('1')
                    ->from('android_management_memberships as membership')
                    ->whereColumn('membership.organization_id', 'binding.organization_id')
                    ->where('membership.user_id', $adminId)));
    }
}
