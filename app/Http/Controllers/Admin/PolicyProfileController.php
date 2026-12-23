<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Location;
use App\Models\PolicyAssignment;
use App\Models\PolicyProfile;
use App\Models\Scopes\OrganizationDeviceScope;
use App\Models\Zone;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PolicyProfileController extends Controller
{
    public function index(): View
    {
        $hiddenAssignments = PolicyAssignment::forHiddenDevices(auth()->id())->select('id');
        $profiles = PolicyProfile::with([
            'assignments' => fn ($query) => $query->whereNotIn('id', $hiddenAssignments),
            'statuses.device',
        ])->orderBy('platform')->orderBy('name')->get();
        $devices = Device::orderBy('name')->get(['id', 'name', 'device_uid', 'platform']);
        $employees = Employee::orderBy('name')->get(['id', 'name']);
        $zones = Zone::orderBy('name')->get(['id', 'name']);
        $locations = Location::orderBy('name')->get(['id', 'name']);

        return view('admin.policies.index', compact('profiles', 'devices', 'employees', 'zones', 'locations'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateProfile($request);

        $profile = PolicyProfile::create([
            'name' => trim($data['name']),
            'platform' => $data['platform'],
            'settings' => $this->normalizeSettings($data),
            'version' => 1,
            'created_by' => auth()->id(),
        ]);

        AuditLogger::log('policy.created', $profile, [
            'name' => $profile->name,
            'platform' => $profile->platform,
            'version' => $profile->version,
        ]);

        return redirect()->route('admin.policies.index')->with('status', "Policy profile '{$profile->name}' created (v1).");
    }

    public function update(Request $request, PolicyProfile $policyProfile): RedirectResponse
    {
        $this->authorizeProfileChanges($policyProfile);
        $data = $this->validateProfile($request, false);

        $policyProfile->update([
            'name' => trim($data['name']),
            'settings' => $this->normalizeSettings($data),
            'version' => $policyProfile->version + 1,
        ]);

        AuditLogger::log('policy.updated', $policyProfile, [
            'name' => $policyProfile->name,
            'platform' => $policyProfile->platform,
            'version' => $policyProfile->version,
        ]);

        return redirect()->route('admin.policies.index')->with('status', "Policy profile '{$policyProfile->name}' updated to v{$policyProfile->version}.");
    }

    public function assign(Request $request, PolicyProfile $policyProfile): RedirectResponse
    {
        $data = $request->validate([
            'target_type' => ['required', 'string', Rule::in(['device', 'employee', 'zone', 'location'])],
            'target_id' => ['required', 'integer', 'min:1'],
        ]);

        $targetColumn = PolicyAssignment::TARGET_COLUMNS[$data['target_type']];
        abort_if(Device::withoutGlobalScope(OrganizationDeviceScope::class)
            ->whereIn('devices.id', OrganizationDeviceScope::hiddenDeviceIds(auth()->id()))
            ->where('devices.platform', $policyProfile->platform)
            ->where('devices.'.$targetColumn, $data['target_id'])
            ->exists(), 404);

        $targetModel = match ($data['target_type']) {
            'device' => Device::find($data['target_id']),
            'employee' => Employee::find($data['target_id']),
            'zone' => Zone::find($data['target_id']),
            'location' => Location::find($data['target_id']),
        };

        if (! $targetModel) {
            return back()->with('error', 'Selected policy assignment target does not exist.');
        }

        if ($data['target_type'] === 'device' && $targetModel->platform !== $policyProfile->platform) {
            return back()->with('error', 'Policy platform does not match the selected device.');
        }

        PolicyAssignment::updateOrCreate(
            [
                'policy_profile_id' => $policyProfile->id,
                'target_type' => $data['target_type'],
                'target_id' => $data['target_id'],
            ],
            [
                'assigned_by' => auth()->id(),
            ]
        );

        AuditLogger::log('policy.assigned', $policyProfile, [
            'target_type' => $data['target_type'],
            'target_id' => $data['target_id'],
            'version' => $policyProfile->version,
        ]);

        return redirect()->route('admin.policies.index')->with('status', "Policy '{$policyProfile->name}' assigned.");
    }

    public function destroy(PolicyProfile $policyProfile): RedirectResponse
    {
        $this->authorizeProfileChanges($policyProfile);
        $meta = ['name' => $policyProfile->name, 'platform' => $policyProfile->platform, 'version' => $policyProfile->version];
        $name = $policyProfile->name;
        $policyProfile->delete();

        AuditLogger::log('policy.deleted', null, $meta);

        return redirect()->route('admin.policies.index')->with('status', "Policy profile '{$name}' deleted.");
    }

    private function authorizeProfileChanges(PolicyProfile $profile): void
    {
        abort_if(PolicyAssignment::forHiddenDevices(auth()->id())
            ->where('policy_profile_id', $profile->id)->exists(), 404);
    }

    private function validateProfile(Request $request, bool $requirePlatform = true): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'platform' => [$requirePlatform ? 'required' : 'sometimes', 'string', Rule::in(['windows', 'android'])],
            'blocked_urls' => ['nullable', 'string', 'max:10000'],
            'disable_incognito' => ['sometimes', 'boolean'],
            'allowed_browsers' => ['nullable', 'string', 'max:2000'],
            'block_message' => ['nullable', 'string', 'max:255'],
            'location_tracking_enabled' => ['sometimes', 'boolean'],
            'location_interval_seconds' => ['sometimes', 'integer', 'min:60', 'max:86400'],
        ]);
    }

    private function normalizeSettings(array $data): array
    {
        $blockedUrls = collect(preg_split('/[\r\n,]+/', (string) ($data['blocked_urls'] ?? '')))
            ->map(fn ($u) => trim((string) $u))
            ->filter(fn ($u) => $u !== '' && strlen($u) <= 500)
            ->unique()
            ->values()
            ->all();

        $allowedBrowsers = collect(preg_split('/[\r\n,]+/', (string) ($data['allowed_browsers'] ?? '')))
            ->map(fn ($p) => trim((string) $p))
            ->filter(fn ($p) => $p !== '' && preg_match('/^[a-zA-Z0-9._-]+$/', $p))
            ->unique()
            ->values()
            ->all();

        if (empty($allowedBrowsers)) {
            $allowedBrowsers = ['com.android.chrome', 'com.company.deviceagent'];
        }

        return [
            'blocked_urls' => $blockedUrls,
            'disable_incognito' => (bool) ($data['disable_incognito'] ?? true),
            'allowed_browsers' => $allowedBrowsers,
            'block_message' => trim((string) ($data['block_message'] ?? 'Blocked by your administrator')),
            'location_tracking_enabled' => (bool) ($data['location_tracking_enabled'] ?? false),
            'location_interval_seconds' => (int) ($data['location_interval_seconds'] ?? config('monitoring.location.default_interval_seconds', 300)),
        ];
    }
}
