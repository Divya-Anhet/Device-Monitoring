<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\EmmDevice;
use App\Models\EmmPolicy;
use App\Models\EmmPolicyVersion;
use App\Models\Scopes\OrganizationDeviceScope;
use App\Services\AuditLogger;
use App\Services\Emm\EmmProvider;
use App\Services\Emm\EmmService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EmmController extends Controller
{
    public function index(EmmProvider $provider): View
    {
        $emmDevices = EmmDevice::with(['device', 'assignments.policy', 'assignments.version'])
            ->latest('id')
            ->get();

        $policies = EmmPolicy::with([
            'versions',
            'assignments' => fn ($query) => $query
                ->where(fn ($assignment) => $assignment->whereNull('emm_device_id')->orWhereHas('emmDevice'))
                ->with('emmDevice'),
        ])
            ->latest('id')
            ->get();

        $basicAndroidDevices = Device::where('platform', 'android')
            ->orderBy('name')
            ->get(['id', 'device_uid', 'name', 'status']);

        return view('admin.emm.index', [
            'emmEnabled' => (bool) config('emm.enabled', false),
            'emmWipeEnabled' => (bool) config('emm.wipe_enabled', false),
            'providerConfigured' => $provider->isConfigured(),
            'providerName' => $provider->name(),
            'capabilities' => $provider->supportedCapabilities(),
            'emmDevices' => $emmDevices,
            'policies' => $policies,
            'basicAndroidDevices' => $basicAndroidDevices,
        ]);
    }

    public function syncDevices(EmmService $emmService): RedirectResponse
    {
        $this->authorizeProviderWideAction();
        $result = $emmService->syncDevices(auth()->user());

        return back()->with($result['ok'] ? 'status' : 'error', $result['message']);
    }

    public function linkDevice(Request $request, EmmDevice $emmDevice): RedirectResponse
    {
        $validated = $request->validate([
            'device_id' => [
                'nullable',
                'integer',
                Rule::exists('devices', 'id')->where('platform', 'android'),
                Rule::unique('emm_devices', 'device_id')->ignore($emmDevice->id),
            ],
        ]);

        if (isset($validated['device_id'])) {
            Device::findOrFail($validated['device_id']);
        }

        $emmDevice->update([
            'device_id' => $validated['device_id'] ?? null,
        ]);

        AuditLogger::log('emm.device_linked', $emmDevice, [
            'device_id' => $emmDevice->device_id,
            'actor_id' => auth()->id(),
        ]);

        return back()->with('status', 'EMM device link updated.');
    }

    public function showDevice(EmmDevice $emmDevice, EmmProvider $provider): View
    {
        $emmDevice->load([
            'device',
            'assignments.policy',
            'assignments.version',
            'commands' => fn ($q) => $q->with('issuer')->latest('id')->limit(30),
        ]);

        $policies = EmmPolicy::orderBy('name')->get(['id', 'name', 'current_version']);

        return view('admin.emm.device', [
            'emmDevice' => $emmDevice,
            'policies' => $policies,
            'capabilities' => $provider->supportedCapabilities(),
            'emmEnabled' => (bool) config('emm.enabled', false),
            'emmWipeEnabled' => (bool) config('emm.wipe_enabled', false),
        ]);
    }

    public function storePolicy(Request $request, EmmService $emmService): RedirectResponse
    {
        $settings = $this->validatePolicySettings($request);
        $unsupported = $emmService->detectUnsupportedFeatures($settings);

        $policy = DB::transaction(function () use ($request, $settings, $unsupported) {
            $policy = EmmPolicy::create([
                'name' => trim((string) $request->input('name')),
                'description' => $request->input('description') ? trim((string) $request->input('description')) : null,
                'provider' => config('emm.provider', 'manageengine'),
                'current_version' => 1,
                'created_by' => auth()->id(),
            ]);

            EmmPolicyVersion::create([
                'emm_policy_id' => $policy->id,
                'version' => 1,
                'settings' => $settings,
                'unsupported_features' => $unsupported,
                'created_by' => auth()->id(),
            ]);

            AuditLogger::log('emm.policy_created', $policy, [
                'name' => $policy->name,
                'version' => 1,
                'unsupported_features' => $unsupported,
            ]);

            return $policy;
        });

        return redirect()
            ->route('admin.emm.index')
            ->with('status', "EMM policy [{$policy->name}] v1 created.");
    }

    public function updatePolicy(Request $request, EmmPolicy $emmPolicy, EmmService $emmService): RedirectResponse
    {
        $settings = $this->validatePolicySettings($request);
        $unsupported = $emmService->detectUnsupportedFeatures($settings);

        $newVersion = DB::transaction(function () use ($request, $emmPolicy, $settings, $unsupported) {
            $locked = EmmPolicy::whereKey($emmPolicy->id)->lockForUpdate()->firstOrFail();
            $nextVer = $locked->current_version + 1;

            $locked->update([
                'name' => trim((string) $request->input('name')),
                'description' => $request->input('description') ? trim((string) $request->input('description')) : null,
                'current_version' => $nextVer,
            ]);

            EmmPolicyVersion::create([
                'emm_policy_id' => $locked->id,
                'version' => $nextVer,
                'settings' => $settings,
                'unsupported_features' => $unsupported,
                'created_by' => auth()->id(),
            ]);

            AuditLogger::log('emm.policy_updated', $locked, [
                'name' => $locked->name,
                'version' => $nextVer,
                'unsupported_features' => $unsupported,
            ]);

            return $nextVer;
        });

        return redirect()
            ->route('admin.emm.index')
            ->with('status', "EMM policy [{$emmPolicy->name}] updated to v{$newVersion}.");
    }

    public function assignPolicy(Request $request, EmmPolicy $emmPolicy, EmmService $emmService): RedirectResponse
    {
        $validated = $request->validate([
            'target_type' => ['sometimes', 'string', Rule::in(['device', 'group'])],
            'emm_device_id' => ['required_unless:target_type,group', 'nullable', 'integer', 'exists:emm_devices,id'],
            'external_group_id' => ['required_if:target_type,group', 'nullable', 'string', 'max:120'],
            'group_name' => ['nullable', 'string', 'max:150'],
        ]);

        $version = $emmPolicy->versions()->firstOrFail();

        if (($validated['target_type'] ?? 'device') === 'group') {
            $this->authorizeProviderWideAction();
            $assignment = $emmService->publishAndAssignToGroup(
                $emmPolicy,
                $version,
                (string) $validated['external_group_id'],
                $validated['group_name'] ?? null,
                auth()->user()
            );
            $targetLabel = $assignment->group_name ?? $assignment->external_group_id;
        } else {
            $emmDevice = EmmDevice::findOrFail($validated['emm_device_id']);
            $assignment = $emmService->publishAndAssignToDevice($emmPolicy, $version, $emmDevice, auth()->user());
            $targetLabel = $emmDevice->device_name ?? $emmDevice->external_device_id;
        }

        $flashKey = $assignment->compliance_status === 'failed' ? 'error' : 'status';
        $message = match ($assignment->compliance_status) {
            'applied' => "Policy [{$emmPolicy->name}] v{$version->version} applied to {$targetLabel}.",
            'unsupported' => "Policy [{$emmPolicy->name}] v{$version->version} assigned with unsupported features noted: {$assignment->error_reason}",
            default => "Policy assignment failed: {$assignment->error_reason}",
        };

        return back()->with($flashKey, $message);
    }

    public function syncCompliance(EmmDevice $emmDevice, EmmService $emmService): RedirectResponse
    {
        $result = $emmService->syncDeviceCompliance($emmDevice, auth()->user());

        return back()->with($result['ok'] ? 'status' : 'error', $result['message']);
    }

    public function issueCommand(Request $request, EmmDevice $emmDevice, EmmService $emmService): RedirectResponse
    {
        $validated = $request->validate([
            'command_type' => ['required', 'string', Rule::in(['lock', 'wipe', 'install_app', 'uninstall_app', 'block_app', 'unblock_app', 'remove_policy'])],
            'app_ids_csv' => ['nullable', 'string', 'max:500'],
            'app_group_ids_csv' => ['nullable', 'string', 'max:500'],
            'profile_id' => ['nullable', 'string', 'max:120'],
            'confirm_device_name' => ['required_if:command_type,wipe', 'nullable', 'string'],
            'password' => ['required_if:command_type,wipe', 'nullable', 'string', 'current_password'],
        ]);

        $type = $validated['command_type'];

        if ($type === 'wipe') {
            if (! config('emm.wipe_enabled', false)) {
                return back()->with('error', 'EMM remote wipe is disabled (EMM_WIPE_ENABLED=false).');
            }
            $expectedName = trim((string) ($emmDevice->device_name ?: $emmDevice->external_device_id));
            if (trim((string) ($validated['confirm_device_name'] ?? '')) !== $expectedName) {
                return back()->with('error', 'Device name confirmation did not match.');
            }
        }

        $payload = [];
        if (in_array($type, ['install_app', 'uninstall_app'], true)) {
            $appIds = array_values(array_filter(array_map('trim', explode(',', (string) ($validated['app_ids_csv'] ?? '')))));
            if ($appIds === []) {
                return back()->with('error', 'Provide at least one ManageEngine App ID.');
            }
            $payload['app_ids'] = $appIds;
        } elseif (in_array($type, ['block_app', 'unblock_app'], true)) {
            $groupIds = array_values(array_filter(array_map('trim', explode(',', (string) ($validated['app_group_ids_csv'] ?? '')))));
            if ($groupIds === []) {
                return back()->with('error', 'Provide at least one ManageEngine App Group ID.');
            }
            $payload['app_group_ids'] = $groupIds;
        } elseif ($type === 'remove_policy') {
            $profileId = trim((string) ($validated['profile_id'] ?? ''));
            if ($profileId === '') {
                return back()->with('error', 'Provide a ManageEngine Profile ID to remove.');
            }
            $payload['profile_id'] = $profileId;
        }

        $cmd = $emmService->issueDeviceCommand($emmDevice, $type, $payload, auth()->user());

        return back()->with(
            $cmd->status === 'applied' ? 'status' : 'error',
            $cmd->status === 'applied'
                ? "EMM command [{$type}] executed."
                : "EMM command [{$type}] {$cmd->status}: {$cmd->error_reason}"
        );
    }

    private function authorizeProviderWideAction(): void
    {
        abort_if(EmmDevice::withoutGlobalScope(OrganizationDeviceScope::class)
            ->whereIn('device_id', OrganizationDeviceScope::hiddenDeviceIds(auth()->id()))
            ->exists(), 404);
    }

    /**
     * @return array<string, mixed>
     */
    protected function validatePolicySettings(Request $request): array
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'passcode_min_length' => ['nullable', 'integer', 'min:4', 'max:16'],
            'passcode_require_alphanumeric' => ['nullable', 'boolean'],
            'passcode_max_failed_attempts' => ['nullable', 'integer', 'min:3', 'max:20'],
            'passcode_auto_lock_minutes' => ['nullable', 'integer', 'min:1', 'max:60'],
            'disable_camera' => ['nullable', 'boolean'],
            'disable_microphone' => ['nullable', 'boolean'],
            'allow_unknown_sources' => ['nullable', 'boolean'],
            'camera_permission_policy' => ['nullable', Rule::in(['user_controlled', 'allow', 'deny'])],
            'mic_permission_policy' => ['nullable', Rule::in(['user_controlled', 'allow', 'deny'])],
            'location_permission_policy' => ['nullable', Rule::in(['user_controlled', 'allow', 'deny'])],
            'kiosk_mode' => ['nullable', Rule::in(['none', 'single', 'multi'])],
            'kiosk_allowed_packages' => ['nullable', 'string', 'max:2000'],
            'kiosk_exit_passcode' => ['nullable', 'string', 'min:4', 'max:16'],
        ]);

        $packages = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) ($v['kiosk_allowed_packages'] ?? ''))
        )));

        return [
            'passcode' => array_filter([
                'min_length' => $v['passcode_min_length'] ?? null,
                'require_alphanumeric' => $request->boolean('passcode_require_alphanumeric'),
                'max_failed_attempts' => $v['passcode_max_failed_attempts'] ?? null,
                'auto_lock_minutes' => $v['passcode_auto_lock_minutes'] ?? null,
            ], fn ($val) => $val !== null && $val !== false),
            'restrictions' => [
                'disable_camera' => $request->boolean('disable_camera'),
                'disable_microphone' => $request->boolean('disable_microphone'),
                'allow_unknown_sources' => $request->boolean('allow_unknown_sources'),
            ],
            'permissions' => [
                'camera_policy' => $v['camera_permission_policy'] ?? 'user_controlled',
                'mic_policy' => $v['mic_permission_policy'] ?? 'user_controlled',
                'location_policy' => $v['location_permission_policy'] ?? 'user_controlled',
            ],
            'kiosk' => [
                'mode' => $v['kiosk_mode'] ?? 'none',
                'allowed_packages' => $packages,
                'exit_passcode' => $v['kiosk_exit_passcode'] ?? null,
            ],
        ];
    }
}
