<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AndroidManagementEnrollment;
use App\Services\AndroidExperienceSettings;
use App\Services\AndroidKioskRecovery;
use App\Services\AndroidPolicySettings;
use App\Services\AndroidPolicySync;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AndroidPolicyController extends Controller
{
    public function __construct(private AndroidPolicySync $sync) {}

    public function organizations(Request $request): JsonResponse
    {
        abort_unless(config('android_management.enabled') && config('android_management.policies_enabled'), 404);
        abort_unless($request->isSecure(), 403);
        abort_unless($request->user()?->isSuperAdmin(), 403);

        return response()->json(DB::table('android_management_organizations as organization')
            ->join('android_management_memberships as member', 'member.organization_id', '=', 'organization.id')
            ->where('member.user_id', $request->user()->id)->orderBy('organization.name')
            ->get(['organization.id', 'organization.name']));
    }

    public function index(Request $request, string $organization): JsonResponse
    {
        $this->authorizeOrganization($request, $organization);

        return response()->json([
            'policies' => $this->policies($organization)->orderBy('id')->simplePaginate(30, pageName: 'policies_page'),
            'groups' => $this->groups($organization)->orderBy('id')->simplePaginate(30, pageName: 'groups_page'),
        ]);
    }

    public function versions(Request $request, string $organization, int $policy): JsonResponse
    {
        $this->authorizeOrganization($request, $organization);
        abort_unless($this->policies($organization)->where('id', $policy)->exists(), 404);
        $versions = DB::table('android_policy_versions')->where('policy_id', $policy)
            ->orderByDesc('version')->simplePaginate(30)
            ->through(function (object $version) {
                $version->settings = json_decode($version->settings, true, flags: JSON_THROW_ON_ERROR);

                return $version;
            });

        return response()->json($versions);
    }

    public function store(Request $request, string $organization): JsonResponse|RedirectResponse
    {
        return $this->publish($request, $organization, null);
    }

    public function update(Request $request, string $organization, int $policy): JsonResponse|RedirectResponse
    {
        return $this->publish($request, $organization, $policy);
    }

    public function rollback(Request $request, string $organization, int $policy): JsonResponse|RedirectResponse
    {
        $this->authorizeOrganization($request, $organization);
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);

        return $this->publish($request, $organization, $policy, (int) $data['version']);
    }

    private function publish(Request $request, string $organization, ?int $policy, ?int $restore = null, bool $experience = false): JsonResponse|RedirectResponse
    {
        return $this->change($request, $organization, function () use ($request, $organization, $policy, $restore, $experience) {
            $current = $policy === null ? null : $this->policies($organization)->where('id', $policy)->first();
            abort_if($policy !== null && ! $current, 404);
            $versions = DB::table('android_policy_versions');
            $latest = $current ? $versions->clone()->where('policy_id', $policy)->latest('version')->first() : null;
            if ($current) {
                $edit = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
                if ((int) $edit['expected_version'] !== (int) $latest?->version) {
                    $message = 'This policy changed. Reload and review version '.$latest?->version.' before publishing.';
                    if ($request->expectsJson()) {
                        abort(409, $message);
                    }

                    throw ValidationException::withMessages(['expected_version' => $message])
                        ->redirectTo(route('admin.android-apps.index', [$organization, 'policy' => $policy]));
                }
            }

            if ($restore === null) {
                $previous = $latest ? json_decode($latest->settings, true, flags: JSON_THROW_ON_ERROR) : AndroidPolicySync::DEFAULTS;
                $previousKiosk = $previous['kiosk'] ?? [];
                $previousAppInventory = $previous['app_inventory'] ?? [];
                unset($previous['kiosk']['selection'], $previous['app_inventory']);
                if ($experience) {
                    $rules = array_values(array_filter($request->input('permission_rows', []), fn ($row) => filled($row['package'] ?? null)));
                    $request->merge(['settings' => array_replace($previous, [
                        'runtime_permissions' => $rules,
                        'kiosk' => ['mode' => $request->input('mode'), 'packages' => $request->input('kiosk_packages', []),
                            'features' => $request->input('kiosk_features', [])],
                    ])]);
                } elseif ($current && $request->boolean('catalog_form')) {
                    $submitted = $request->validate(['settings' => ['required', 'array']]);
                    $request->merge(['settings' => array_replace(
                        array_intersect_key($previous, AndroidExperienceSettings::DEFAULTS),
                        $submitted['settings'] + ['app_packages' => []],
                    )]);
                }
                $data = AndroidPolicySettings::validate($request, $organization, $previousKiosk, $previousAppInventory);
                $name = $data['name'];
                $settings = $data['settings'];
            } else {
                $old = $versions->clone()->where('policy_id', $policy)->where('version', $restore)->first();
                abort_unless($old, 404);
                $name = $current->name;
                $settings = json_decode($old->settings, true, flags: JSON_THROW_ON_ERROR);
            }

            if ($policy === null) {
                $policy = DB::table('android_policies')->insertGetId([
                    'organization_id' => $organization, 'name' => $name, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                $this->policies($organization)->where('id', $policy)->update(['name' => $name, 'updated_at' => now()]);
            }

            $version = 1 + (int) $latest?->version;
            $versions->insert([
                'policy_id' => $policy, 'version' => $version, 'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
                'restored_from_version' => $restore,
                'created_at' => now(), 'created_by' => $request->user()->id,
            ]);
            $this->audit($organization, $restore === null ? 'published' : 'rolled_back', [
                'policy_id' => $policy, 'version' => $version, 'restored_version' => $restore,
            ]);

            if ($request->boolean('catalog_form') && ! $request->expectsJson()) {
                return redirect()->route('admin.android-apps.index', [$organization, 'policy' => $policy])
                    ->with('status', $restore === null ? 'Policy version published.' : 'Rollback version published. Waiting for device synchronization.');
            }

            return response()->json(['id' => $policy, 'version' => $version, 'name' => $name, 'settings' => $settings], $current ? 200 : 201);
        });
    }

    public function storeGroup(Request $request, string $organization): JsonResponse|RedirectResponse
    {
        return $this->change($request, $organization, function () use ($request, $organization) {
            $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
            if ($this->groups($organization)->where('name', $data['name'])->exists()) {
                throw ValidationException::withMessages(['name' => 'A group already uses this name.']);
            }
            $id = DB::table('android_policy_groups')->insertGetId(['organization_id' => $organization, 'name' => $data['name']]);
            $this->audit($organization, 'group_created', ['group_id' => $id]);

            return $request->expectsJson()
                ? response()->json(['id' => $id, 'name' => $data['name']], 201)
                : back()->with('status', 'Policy group created.');
        });
    }

    public function assignGroup(Request $request, string $organization, int $group): JsonResponse|RedirectResponse
    {
        return $this->change($request, $organization, function () use ($request, $organization, $group) {
            $target = $this->groups($organization)->where('id', $group);
            abort_unless($target->exists(), 404);
            $data = $request->validate(['policy_id' => ['present', 'nullable', 'integer', 'min:1']]);
            $policy = $data['policy_id'];
            $this->checkPolicy($organization, $policy);
            if ($policy !== null) {
                $members = AndroidManagementEnrollment::where('organization_id', $organization)
                    ->where('state', '<>', AndroidManagementEnrollment::STANDARD_MONITORING)
                    ->whereIn('device_id', DB::table('android_policy_devices')->where('group_id', $group)->select('device_id'));
                foreach ($members->cursor() as $member) {
                    $this->checkCapability($member);
                }
            }
            $target->update(['policy_id' => $policy]);
            $this->audit($organization, 'group_assigned', ['group_id' => $group, 'policy_id' => $policy]);

            return ! $request->expectsJson() && $request->boolean('catalog_form')
                ? back()->with('status', 'Group policy assignment saved.')
                : response()->json(['group_id' => $group, 'policy_id' => $policy]);
        });
    }



    public function assignDevice(Request $request, string $organization, int $device): JsonResponse|RedirectResponse
    {
        return $this->change($request, $organization, function () use ($request, $organization, $device) {
            $enrollment = AndroidManagementEnrollment::where('organization_id', $organization)->findOrFail($device);
            abort_if($enrollment->isStandardMonitoring(), 409, 'Authorize Fully Managed Android before changing this device policy.');
            $data = $request->validate([
                'policy_id' => ['present', 'nullable', 'integer', 'min:1'],
                'group_id' => ['present', 'nullable', 'integer', 'min:1'],
            ]);
            $this->checkPolicy($organization, $data['policy_id']);
            $group = $data['group_id'] === null ? null : $this->groups($organization)->where('id', $data['group_id'])->first();
            abort_if($data['group_id'] !== null && ! $group, 404);
            if ($data['policy_id'] !== null || $group?->policy_id !== null) {
                $this->checkCapability($enrollment);
            }
            DB::table('android_policy_devices')->updateOrInsert(['device_id' => $device], $data);
            $this->audit($organization, 'device_assigned', ['device_id' => $device] + $data);

            return ! $request->expectsJson() && $request->boolean('catalog_form')
                ? back()->with('status', 'Device policy assignment saved.')
                : response()->json(['device_id' => $device] + $data);
        });
    }

    public function saveExperience(Request $request, string $organization): JsonResponse|RedirectResponse
    {
        $this->authorizeOrganization($request, $organization);
        abort_unless(config('android_management.experience_enabled') && config('android_management.enterprise_apps_enabled'), 404);
        $form = $request->validate(['policy_id' => ['nullable', 'integer', 'min:1'], 'mode' => ['required', 'string'], 'permission_rows' => ['sometimes', 'array', 'max:40'],
            'permission_rows.*' => ['array:package,permission,state']]);
        $policyId = isset($form['policy_id']) ? (int) $form['policy_id'] : null;
        $formChoices = $request->validate([
            'kiosk_packages' => ['sometimes', 'array', 'list', 'max:8'],
            'kiosk_packages.*' => ['string', 'max:191'],
            'kiosk_installed' => ['sometimes', 'array', 'list', 'max:8'],
            'kiosk_installed.*' => ['string', 'max:191'],
            'kiosk_mixed' => ['sometimes', 'array', 'max:2500'],
            'kiosk_mixed.*' => ['nullable', 'in:installed,catalog'],
        ]);
        $packages = $formChoices['kiosk_packages'] ?? [];
        $installed = $formChoices['kiosk_installed'] ?? [];
        foreach ($formChoices['kiosk_mixed'] ?? [] as $package => $source) {
            if ($source === 'catalog') {
                $packages[] = $package;
            } elseif ($source === 'installed') {
                $installed[] = $package;
            }
        }
        $request->merge(['catalog_form' => true, 'kiosk_packages' => [...$packages, ...$installed],
            'kiosk_installed' => $installed]);

        return $this->publish($request, $organization, $policyId, experience: true);
    }

    public function deactivateKiosk(Request $request, string $organization, int $device, AndroidKioskRecovery $recovery): JsonResponse|RedirectResponse
    {
        abort_unless(config('android_management.experience_enabled') && config('android_management.enterprise_apps_enabled'), 404);

        return $this->change($request, $organization, function () use ($request, $organization, $device, $recovery) {
            $enrollment = AndroidManagementEnrollment::where('organization_id', $organization)->findOrFail($device);
            abort_if($enrollment->isStandardMonitoring(), 409, 'This device uses Standard Monitoring.');
            $version = $this->sync->version($enrollment);
            abort_unless($version && (json_decode($version->settings, true)['kiosk']['mode'] ?? 'off') !== 'off', 409);
            $recovery->recordExit($enrollment, $version->id, 'remote_administrator');

            return $request->expectsJson()
                ? response()->json(['status' => 'deactivation_requested'], 202)
                : back()->with('status', 'Kiosk deactivation requested for this device.');
        });
    }

    public function issueKioskRecovery(Request $request, string $organization, int $device, AndroidKioskRecovery $recovery): JsonResponse
    {
        abort_unless(config('android_management.experience_enabled') && config('android_management.enterprise_apps_enabled'), 404);

        return $this->change($request, $organization, function () use ($organization, $device, $recovery) {
            $enrollment = AndroidManagementEnrollment::where('organization_id', $organization)->findOrFail($device);
            $this->checkCapability($enrollment);

            return response()->json(['recovery_code' => $recovery->issue($enrollment)])->header('Cache-Control', 'no-store, private');
        });
    }

    public function retry(Request $request, string $organization, int $device): JsonResponse|RedirectResponse
    {
        return $this->change($request, $organization, function () use ($request, $organization, $device) {
            $enrollment = AndroidManagementEnrollment::where('organization_id', $organization)->findOrFail($device);
            $this->checkCapability($enrollment);
            $version = $this->sync->version($enrollment);
            $last = $this->sync->latest($device);
            abort_unless($last?->status === 'failed' && $this->sync->matches($last, $version), 409);
            $command = $this->sync->queue($enrollment, $version, $request->user()->id, $last->payload['settings']);
            $this->audit($organization, 'retry_requested', ['device_id' => $device, 'command_id' => $command->id]);

            return $request->expectsJson()
                ? response()->json(['command_id' => $command->id, 'status' => $command->status], 202)
                : back()->with('status', 'Policy retry queued for the next device check-in.');
        });
    }

    public function compliance(Request $request, string $organization): JsonResponse
    {
        $this->authorizeOrganization($request, $organization);
        $devices = AndroidManagementEnrollment::where('organization_id', $organization)->with('device')
            ->orderBy('device_id')->simplePaginate(30)->through(fn (AndroidManagementEnrollment $enrollment) => $this->sync->complianceFor($enrollment));

        return response()->json($devices);
    }

    private function authorizeOrganization(Request $request, string $organization): void
    {
        abort_unless(config('android_management.enabled') && config('android_management.policies_enabled'), 404);
        abort_unless($request->isSecure(), 403);
        abort_unless($request->user()?->isSuperAdmin() && DB::table('android_management_memberships')
            ->where('organization_id', $organization)->where('user_id', $request->user()->id)->exists(), 404);
    }

    private function change(Request $request, string $organization, callable $callback): JsonResponse|RedirectResponse
    {
        $this->authorizeOrganization($request, $organization);

        return DB::transaction(function () use ($request, $organization, $callback) {
            $this->sync->lockOrganization($organization, writeFirst: true);
            $this->authorizeOrganization($request, $organization);

            return $callback();
        }, 3);
    }

    private function policies(string $organization): \Illuminate\Database\Query\Builder
    {
        return DB::table('android_policies')->where('organization_id', $organization);
    }

    private function groups(string $organization): \Illuminate\Database\Query\Builder
    {
        return DB::table('android_policy_groups')->where('organization_id', $organization);
    }

    private function checkPolicy(string $organization, ?int $policy): void
    {
        abort_if($policy !== null && ! $this->policies($organization)->where('id', $policy)->exists(), 404);
    }

    private function checkCapability(AndroidManagementEnrollment $enrollment): void
    {
        if (! $this->sync->supports($enrollment) || ! $enrollment->device?->isEnrolled()
            || $enrollment->device->platform !== 'android') {
            throw ValidationException::withMessages(['device' => 'An enrolled Android 12+ Device Owner with active admin is required.']);
        }
    }

    private function audit(string $organization, string $action, array $context): void
    {
        AuditLogger::log('android_policy.'.$action, null, ['organization_id' => $organization] + $context);
    }
}

