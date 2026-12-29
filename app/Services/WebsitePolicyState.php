<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Support\Facades\DB;

class WebsitePolicyState
{
    public function snapshot(Device $device): ?array
    {
        $binding = DB::table('website_managed_devices')->where('device_id', $device->id)->first();
        if (! $binding) {
            return null;
        }

        $organization = $binding->organization_id;
        $revision = (int) DB::table('website_policy_revisions')->where('organization_id', $organization)->max('id');
        $group = $binding->group_id;
        $targets = ['device' => (string) $device->id, 'group' => (string) $group, 'platform' => $device->platform];

        foreach ($targets as $kind => $target) {
            $policy = DB::table('website_policy_assignments as a')
                ->join('website_policies as p', 'a.policy_id', '=', 'p.id')
                ->join('website_policy_versions as v', fn ($join) => $join->on('v.policy_id', '=', 'p.id')->on('v.version', '=', 'p.version'))
                ->where('a.organization_id', $organization)->where('p.organization_id', $organization)
                ->where('a.kind', $kind)->where('a.target', $target)->where('p.enabled', true)
                ->first(['p.id', 'p.name', 'p.version', 'v.mode', 'v.rules']);
            if ($policy) {
                return [
                    'organization' => $organization, 'revision' => $revision, 'policy_id' => (int) $policy->id,
                    'name' => $policy->name, 'version' => (int) $policy->version, 'mode' => $policy->mode,
                    'rules' => json_decode($policy->rules, true, 512, JSON_THROW_ON_ERROR),
                ];
            }
        }

        return ['organization' => $organization, 'revision' => $revision, 'policy_id' => null,
            'name' => null, 'version' => null, 'mode' => 'unrestricted', 'rules' => []];
    }

    public function lock(string $organization): void
    {
        DB::table('android_management_organizations')->where('id', $organization)->lockForUpdate()->first();
    }

    public function advance(string $organization): void
    {
        DB::table('website_policy_revisions')->insert(['organization_id' => $organization]);
    }
}
