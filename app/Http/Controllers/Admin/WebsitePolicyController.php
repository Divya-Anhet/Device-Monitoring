<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Services\AuditLogger;
use App\Services\WebsitePolicyState;
use App\Services\WebsiteRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WebsitePolicyController extends Controller
{
    public function __construct(private WebsitePolicyState $state) {}

    public function index(Request $request)
    {
        $organizations = DB::table('android_management_organizations as o')
            ->join('android_management_memberships as m', 'm.organization_id', '=', 'o.id')
            ->where('m.user_id', $request->user()->id)->orderBy('o.name')->get(['o.id', 'o.name']);
        $organization = $request->query('organization', $organizations->first()?->id);
        abort_if($organization !== null && ! $organizations->contains('id', $organization), 404);
        $policies = $this->table('website_policies', $organization)->orderBy('name')->get();
        $assignments = $this->table('website_policy_assignments', $organization)->get();
        $groups = $this->table('android_policy_groups', $organization)->orderBy('name')->get();
        $history = \App\Models\AuditLog::where('action', 'website_policy.assignment_changed')
            ->where('meta->organization_id', $organization)->latest('id')->limit(25)->get();
        $versions = DB::table('website_policy_versions')->whereIn('policy_id', $policies->pluck('id'))->orderByDesc('version')->get()->groupBy('policy_id');
        $devices = Device::whereIn('platform', ['android', 'windows'])
            ->when($organization === null, fn ($query) => $query->whereRaw('1 = 0'))
            ->whereNotIn('id', DB::table('android_management_enrollments')->where('organization_id', '!=', $organization)->select('device_id'))
            ->whereNotIn('id', DB::table('website_managed_devices')->where('organization_id', '!=', $organization)->select('device_id'))
            ->orderBy('name')->paginate(50)->withQueryString();
        $states = $this->table('website_managed_devices', $organization)->whereIn('device_id', $devices->getCollection()->modelKeys())->get()->keyBy('device_id');
        $revision = (int) $this->table('website_policy_revisions', $organization)->max('id');

        $events = $this->accessEvents($organization, $request)->orderByDesc('website_access_events.id')->limit(50)->get();

        return view('admin.website-management', compact('organizations', 'organization', 'policies', 'assignments', 'groups', 'versions', 'devices', 'states', 'revision', 'events', 'history'));
    }

    public function publish(Request $request, string $organization)
    {
        $this->authorizeOrganization($request, $organization);
        $data = $request->validate([
            'policy_id' => ['nullable', 'integer'], 'version' => ['required', 'integer', 'min:0'],
            'name' => ['required', 'string', 'max:120'], 'enabled' => ['required', 'boolean'],
            'mode' => ['required', Rule::in(['unrestricted', 'allowlist', 'blocklist'])],
            'rules' => ['nullable', 'string', 'max:16000'], 'restore' => ['nullable', 'integer', 'min:1'],
        ]);
        DB::transaction(function () use ($request, $organization, $data) {
            $this->state->lock($organization);
            $this->authorizeOrganization($request, $organization);
            $policies = $this->table('website_policies', $organization);
            $policy = empty($data['policy_id']) ? null : (clone $policies)->where('id', $data['policy_id'])->first();
            abort_if(! empty($data['policy_id']) && ! $policy, 404);
            abort_unless((int) ($policy->version ?? 0) === (int) $data['version'], 409, 'This policy changed. Reload and review the latest version.');
            $rules = array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/', $data['rules'] ?? '')))));
            abort_if(count($rules) > 250, 422, 'A website policy supports up to 250 rules.');
            $rulePayload = json_encode(array_map([WebsiteRules::class, 'parse'], $rules), JSON_THROW_ON_ERROR);
            $values = ['name' => $data['name'], 'enabled' => (bool) $data['enabled'],
                'mode' => $data['mode'], 'rules' => $rulePayload];
            if (! empty($data['restore'])) {
                abort_unless($policy, 404);
                $previous = DB::table('website_policy_versions')->where('policy_id', $policy->id)->where('version', $data['restore'])->first();
                abort_unless($previous, 404);
                $values = ['name' => $previous->name, 'enabled' => $previous->enabled, 'mode' => $previous->mode, 'rules' => $previous->rules];
            }
            $version = (int) $data['version'] + 1;
            $metadata = ['name' => $values['name'], 'enabled' => $values['enabled'], 'version' => $version, 'updated_at' => now()];
            if ($policy) {
                (clone $policies)->where('id', $policy->id)->update($metadata);
                $id = $policy->id;
            } else {
                $id = DB::table('website_policies')->insertGetId($metadata + ['organization_id' => $organization, 'created_at' => now()]);
            }
            DB::table('website_policy_versions')->insert($values + [
                'policy_id' => $id, 'version' => $version, 'created_by' => $request->user()->id, 'created_at' => now(),
            ]);
            $this->state->advance($organization);
            $this->audit('published', $organization, ['policy_id' => $id, 'version' => $version, 'restored_from' => $data['restore'] ?? null]);
        }, 3);

        return $this->backToOrganization($organization);
    }

    public function bind(Request $request, string $organization)
    {
        $this->authorizeOrganization($request, $organization);
        $data = $request->validate(['device_id' => ['required', 'integer'], 'group_id' => ['nullable', 'integer']]);
        DB::transaction(function () use ($request, $organization, $data) {
            $device = Device::whereIn('platform', ['android', 'windows'])->lockForUpdate()->findOrFail($data['device_id']);
            $this->state->lock($organization);
            $this->authorizeOrganization($request, $organization);
            $current = DB::table('website_managed_devices')->where('device_id', $device->id)->value('organization_id');
            $android = AndroidManagementEnrollment::find($device->id);
            abort_if(($current && $current !== $organization) || ($android && $android->organization_id !== $organization), 404);
            $group = $data['group_id'] ?? null;
            abort_if($group && ! $this->table('android_policy_groups', $organization)->where('id', $group)->exists(), 404);
            DB::table('website_managed_devices')->updateOrInsert(['device_id' => $device->id], ['organization_id' => $organization, 'group_id' => $group]);
            $this->state->advance($organization);
            $this->audit('device_bound', $organization, ['device_id' => $device->id, 'group_id' => $group]);
        }, 3);

        return $this->backToOrganization($organization);
    }

    public function assign(Request $request, string $organization)
    {
        $this->authorizeOrganization($request, $organization);
        $data = $request->validate(['kind' => ['required', Rule::in(['device', 'group', 'platform'])],
            'target' => ['required', 'string', 'max:25'], 'policy_id' => ['nullable', 'integer']]);
        DB::transaction(function () use ($request, $organization, $data) {
            $this->state->lock($organization);
            $this->authorizeOrganization($request, $organization);
            $target = $data['target'];
            $valid = match ($data['kind']) {
                'platform' => in_array($target, ['android', 'windows'], true),
                'device' => ctype_digit($target) && $this->table('website_managed_devices', $organization)->where('device_id', $target)->exists(),
                'group' => ctype_digit($target) && $this->table('android_policy_groups', $organization)->where('id', $target)->exists(),
            };
            abort_unless($valid, 404);
            $policy = $data['policy_id'] ?? null;
            abort_if($policy && ! $this->table('website_policies', $organization)->where('id', $policy)->exists(), 404);
            $key = ['organization_id' => $organization, 'kind' => $data['kind'], 'target' => $target];
            $previous = DB::table('website_policy_assignments')->where($key)->value('policy_id');
            if ($policy) {
                DB::table('website_policy_assignments')->updateOrInsert($key, ['policy_id' => $policy]);
            } else {
                DB::table('website_policy_assignments')->where($key)->delete();
            }
            $this->state->advance($organization);
            $this->audit('assignment_changed', $organization, $data + ['previous_policy_id' => $previous]);
        }, 3);

        return $this->backToOrganization($organization);
    }

    public function export(Request $request, string $organization)
    {
        $this->authorizeOrganization($request, $organization);
        $platform = $request->validate(['platform' => ['nullable', Rule::in(['android', 'windows'])]])['platform'] ?? null;
        $records = $this->table('website_managed_devices', $organization)
            ->join('devices', 'devices.id', '=', 'website_managed_devices.device_id')
            ->when($platform, fn ($query) => $query->where('devices.platform', $platform))
            ->select('website_managed_devices.*', 'devices.device_uid', 'devices.platform');
        $revision = (int) $this->table('website_policy_revisions', $organization)->max('id');
        $this->audit('compliance_exported', $organization, ['platform' => $platform]);

        return response()->streamDownload(function () use ($records, $revision) {
            $out = fopen('php://output', 'wb');
            fputcsv($out, ['device_uid', 'platform', 'status', 'scope', 'reason', 'reported_revision', 'reported_at'], ',', '"', '');
            foreach ($records->lazyById(500, 'website_managed_devices.device_id', 'device_id') as $row) {
                $uid = preg_match('/^DEV-[A-Z0-9]{8}$/D', $row->device_uid) ? $row->device_uid : '';
                fputcsv($out, [$uid, $row->platform, self::displayStatus($row, $revision),
                    $row->scope, $row->reason, $row->reported_revision, $row->reported_at], ',', '"', '');
            }
            fclose($out);
        }, 'website-compliance.csv', ['Content-Type' => 'text/csv', 'Cache-Control' => 'no-store']);
    }

    public function exportAccess(Request $request, string $organization)
    {
        $this->authorizeOrganization($request, $organization);
        $events = $this->accessEvents($organization, $request);
        $this->audit('access_exported', $organization, []);

        return response()->streamDownload(function () use ($events) {
            $out = fopen('php://output', 'wb');
            fputcsv($out, ['device_uid', 'host', 'decision', 'observed_at', 'policy_name', 'policy_version', 'policy_revision', 'scope'], ',', '"', '');
            foreach ($events->lazyById(500, 'website_access_events.id', 'id') as $event) {
                $uid = preg_match('/^DEV-[A-Z0-9]{8}$/D', $event->device_uid) ? $event->device_uid : '';
                $name = $event->policy_name ?? '';
                if (preg_match('/\A[\s]*[=+@-]/u', $name) || preg_match('/\A[\t\r\n]/', $name)) {
                    $name = "'".$name;
                }
                fputcsv($out, [$uid, $event->host, $event->decision, $event->observed_at,
                    $name, $event->policy_version, $event->revision, 'android_work_browser'], ',', '"', '');
            }
            fclose($out);
        }, 'website-access.csv', ['Content-Type' => 'text/csv', 'Cache-Control' => 'no-store']);
    }

    private function accessEvents(?string $organization, Request $request)
    {
        $decision = $request->validate(['decision' => ['nullable', Rule::in(['allowed', 'blocked'])]])['decision'] ?? null;

        return $this->table('website_access_events', $organization)
            ->join('devices', 'devices.id', '=', 'website_access_events.device_id')
            ->when($decision, fn ($query) => $query->where('decision', $decision))
            ->select('website_access_events.*', 'devices.device_uid');
    }

    public static function displayStatus(object $row, int $revision): string
    {
        if ($row->reported_at && \Illuminate\Support\Carbon::parse($row->reported_at)->lt(now()->subMinutes(10))) {
            return 'stale';
        }

        return (int) $row->reported_revision !== $revision || ! $row->reported_at ? 'pending' : $row->status;
    }

    private function authorizeOrganization(Request $request, string $organization): void
    {
        abort_unless($request->user()->isSuperAdmin() && $this->table('android_management_memberships', $organization)
            ->where('user_id', $request->user()->id)->exists(), 404);
    }

    private function table(string $table, ?string $organization)
    {
        return DB::table($table)->where('organization_id', $organization);
    }

    private function audit(string $action, string $organization, array $data): void
    {
        AuditLogger::log('website_policy.'.$action, null, ['organization_id' => $organization] + $data);
    }

    private function backToOrganization(string $organization)
    {
        return redirect()->route('admin.website-management.index', ['organization' => $organization]);
    }
}
