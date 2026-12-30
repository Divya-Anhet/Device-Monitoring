<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\ManagedApp;
use App\Services\AndroidApkUploadLimits;
use App\Services\AndroidAppJobs;
use App\Services\AndroidKioskApplications;
use App\Services\AndroidPolicySync;
use App\Services\ApprovedAndroidApk;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AndroidAppController extends Controller
{
    public function index(Request $request, string $organization, AndroidAppJobs $jobs, AndroidPolicySync $policy): View|JsonResponse
    {
        $this->authorizeOrg($request, $organization);
        $apps = ManagedApp::where('organization_id', $organization)->orderBy('package_id')->orderByDesc('version_code')->paginate(25);
        $devices = AndroidManagementEnrollment::where('organization_id', $organization)
            ->with('device')->orderBy('device_id')->limit(200)->get();
        $groups = DB::table('android_policy_groups')->where('organization_id', $organization)->orderBy('name')->limit(200)->get();
        foreach ($devices as $enrollment) {
            $jobs->expire($enrollment->device_id);
        }
        $policies = collect();
        $compliance = collect();
        $editPolicy = $editVersion = $versions = $policyDevices = $approvedPackages = $policyGroups = $policyCommands = null;
        $policySettings = [];
        $kioskTargets = $kioskInventory = $kioskCatalog = collect();
        $kioskDevice = $kioskGroup = null;
        if (! $request->expectsJson()) {
            $policies = DB::table('android_policies')->where('organization_id', $organization)->orderBy('name')->get();
            $policyGroups = DB::table('android_policy_groups')->where('organization_id', $organization)->orderBy('name')->get();
            if ($request->filled('policy')) {
                $editPolicy = $policies->firstWhere('id', $request->integer('policy'));
                abort_unless($editPolicy, 404);
                $history = DB::table('android_policy_versions')->where('policy_id', $editPolicy->id)->latest('version');
                $editVersion = (clone $history)->first();
                $versions = $history->simplePaginate(10, pageName: 'versions')->withQueryString();
                $policySettings = json_decode($editVersion->settings, true, flags: JSON_THROW_ON_ERROR);
            }
            if (config('android_management.experience_enabled')) {
                $scope = $request->validate(['kiosk_target' => ['nullable', 'regex:/^(device|group):[1-9][0-9]{0,17}$/D']])['kiosk_target'] ?? '';
                if ($scope !== '') {
                    [$kind, $id] = explode(':', $scope);
                    $kioskDevice = $kind === 'device' ? (int) $id : null;
                    $kioskGroup = $kind === 'group' ? (int) $id : null;
                    $kioskTargets = AndroidKioskApplications::targets($organization, $kioskDevice, $kioskGroup);
                }
                $kioskInventory = AndroidKioskApplications::inventory($kioskTargets);
                $kioskCatalog = AndroidKioskApplications::catalog($organization);
            }
            $policyDevices = AndroidManagementEnrollment::where('organization_id', $organization)->with('device')
                ->orderBy('device_id')->simplePaginate(15, pageName: 'policy_devices')->withQueryString();
            $compliance = $policy->complianceBatch($policyDevices->getCollection())->keyBy('device_id');
            $approvedPackages = ManagedApp::where('organization_id', $organization)->select('package_id')->distinct()->orderBy('package_id')->get();
            $policyCommands = DeviceCommand::where('type', AndroidPolicySync::COMMAND)->with('device')
                ->whereIn('device_id', AndroidManagementEnrollment::where('organization_id', $organization)->select('device_id'))
                ->latest('id')->simplePaginate(15, pageName: 'policy_history')->withQueryString();
        }
        $commands = DeviceCommand::where('type', AndroidAppJobs::TYPE)
            ->whereIn('device_id', AndroidManagementEnrollment::where('organization_id', $organization)->select('device_id'))
            ->latest('id')->paginate(25, pageName: 'history');

        return $request->expectsJson()
            ? response()->json(compact('apps', 'groups', 'commands'))
            : view('admin.apps.android-enterprise', compact('apps', 'devices', 'groups', 'commands', 'organization', 'compliance', 'policies',
                'editPolicy', 'editVersion', 'versions', 'policySettings', 'policyDevices', 'approvedPackages', 'policyGroups', 'policyCommands',
                'kioskTargets', 'kioskInventory', 'kioskCatalog', 'kioskDevice', 'kioskGroup'));
    }

    public function refreshInventory(Request $request, string $organization, int $device, AndroidPolicySync $policy): JsonResponse|RedirectResponse
    {
        $this->authorizeOrg($request, $organization);
        abort_unless(config('android_management.experience_enabled'), 404);

        DB::transaction(function () use ($request, $organization, $device, $policy) {
            $enrollment = AndroidManagementEnrollment::where('organization_id', $organization)->findOrFail($device);
            $current = Device::lockForUpdate()->findOrFail($device);
            $enrollment->refresh();
            abort_unless($enrollment->organization_id === $organization, 404);
            if (! $policy->supports($enrollment) || $current->platform !== 'android' || ! $current->isEnrolled()) {
                throw ValidationException::withMessages(['inventory' => 'An enrolled Android Device Owner with active management is required.']);
            }
            if (! ($enrollment->capabilities['inventory_refresh'] ?? false)) {
                throw ValidationException::withMessages(['inventory' => 'Wait for an updated Android Agent to check in. Older agents can continue periodic inventory sync.']);
            }
            if ($enrollment->pendingInventoryRefresh() === null) {
                $enrollment->forceFill([
                    'inventory_refresh_id' => (string) Str::uuid(),
                    'inventory_refresh_requested_at' => now(),
                    'inventory_refresh_completed_at' => null,
                ])->save();
                AuditLogger::log('android_app.inventory_refresh_requested', $current, ['organization_id' => $organization]);
            }
        }, 3);

        $message = 'Inventory refresh queued. Check the selected device after its next Android Agent heartbeat.';

        return $request->expectsJson() ? response()->json(['message' => $message], 202) : back()->with('status', $message);
    }

    public function analyzeApk(Request $request, string $organization, ApprovedAndroidApk $packages): JsonResponse
    {
        $this->authorizeOrg($request, $organization);
        $apk = AndroidApkUploadLimits::validateFile($request);
        try {
            $metadata = $packages->analyze($organization, $apk);
        } catch (ValidationException $error) {
            if (isset($error->errors()['signature'])) {
                return response()->json(['message' => $error->errors()['signature'][0], 'signer_status' => 'invalid_signature'], 422);
            }
            throw $error;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
            if ($error->getStatusCode() !== 503) {
                throw $error;
            }
            return response()->json(['message' => $error->getMessage(), 'signer_status' => 'unable_to_verify'], 503);
        }

        return response()->json(['metadata' => $metadata, 'review' => Crypt::encrypt([
            'organization' => $organization, 'user' => $request->user()->id,
            'sha256' => $metadata['sha256'], 'expires' => now()->addMinutes(20)->timestamp,
        ])])->header('Cache-Control', 'no-store');
    }

    public function upload(Request $request, string $organization, ApprovedAndroidApk $packages): JsonResponse|RedirectResponse
    {
        $this->authorizeOrg($request, $organization);
        $apk = AndroidApkUploadLimits::validateFile($request);
        $data = $request->validate([
            'review' => ['sometimes', 'required', 'string', 'max:2048'],
            'name' => ['required_without:review', 'nullable', 'string', 'max:120'],
            'package_id' => ['exclude_with:review', 'required', 'string', 'max:191'],
            'version_code' => ['exclude_with:review', 'required', 'integer', 'min:1'],
            'sha256' => ['exclude_with:review', 'required', 'regex:/^[0-9a-f]{64}$/i'],
        ]);
        if (isset($data['review'])) {
            try {
                $review = Crypt::decrypt($data['review']);
            } catch (DecryptException) {
                $review = [];
            }
            abort_unless(($review['organization'] ?? null) === $organization && ($review['user'] ?? null) === $request->user()->id, 404);
            if (now()->timestamp >= $review['expires']) {
                throw ValidationException::withMessages(['apk' => 'The APK review expired. Analyze the selected file again.']);
            }
            $data['sha256'] = $review['sha256'];
        }
        try {
            $app = $packages->ingest($organization, $apk, $data, $request->user()->id);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
            if ($request->expectsJson() || ! in_array($error->getStatusCode(), [503, 507], true)) {
                throw $error;
            }

            return back()->withInput($request->except('apk'))->withErrors(['apk' => $error->getMessage()]);
        }
        AuditLogger::log('android_app.uploaded', $app, ['organization_id' => $organization, 'package_id' => $app->package_id]);

        $request->session()->flash('status', 'Approved APK uploaded.');

        return $request->expectsJson() ? response()->json($app, 201) : back();
    }

    public function dispatch(Request $request, string $organization, int $app, AndroidAppJobs $jobs, AndroidPolicySync $policy): JsonResponse|RedirectResponse
    {
        $this->authorizeOrg($request, $organization);
        $package = ManagedApp::where('organization_id', $organization)->findOrFail($app);
        $data = $request->validate([
            'target_type' => ['required', Rule::in(['device', 'group'])],
            'target_id' => ['required', 'integer', 'min:1'],
            'action' => ['required', Rule::in(['install', 'uninstall', 'block', 'unblock'])],
        ]);
        $commands = DB::transaction(function () use ($request, $organization, $policy, $jobs, $data, $package) {
            $policy->lockOrganization($organization);
            $this->authorizeOrg($request, $organization);
            $targets = AndroidManagementEnrollment::where('organization_id', $organization);
            if ($data['target_type'] === 'group') {
                abort_unless(DB::table('android_policy_groups')->where('organization_id', $organization)
                    ->where('id', $data['target_id'])->exists(), 404);
                $targets->whereIn('device_id', DB::table('android_policy_devices')->where('group_id', $data['target_id'])->select('device_id'));
            } else {
                $targets->whereKey($data['target_id']);
            }
            $members = $targets->with('device')->limit(201)->get();
            abort_if($members->isEmpty(), 404, 'No authorized target devices.');
            abort_if($members->count() > 200, 422, 'Group deployment supports up to 200 devices per operation.');

            return $members->map(fn ($member) => $jobs->enqueue($member, $package, $data['action'], $request->user()->id)->id);
        }, 3);

        return $request->expectsJson() ? response()->json(['commands' => $commands], 202) : back()->with('status', 'App action queued.');
    }

    public function decideSigner(Request $request, string $organization, AndroidPolicySync $policy): JsonResponse|RedirectResponse
    {
        $this->authorizeOrg($request, $organization);
        $data = $request->validate([
            'fingerprint' => ['required', 'string', 'regex:/\A[0-9a-fA-F]{64}\z/D'],
            'approved' => ['required', 'boolean'],
            'confirm' => ['accepted'],
            'identity_verified' => [Rule::excludeIf(fn () => ! $request->boolean('approved')), 'required', 'accepted'],
            'reason' => ['required', 'string', 'max:200'],
        ]);
        $fingerprint = strtolower($data['fingerprint']);
        $approved = (bool) $data['approved'];
        DB::transaction(function () use ($request, $organization, $policy, $data, $fingerprint, $approved) {
            $policy->lockOrganization($organization, writeFirst: true);
            $this->authorizeOrg($request, $organization);
            $previous = \App\Services\AndroidSignerTrust::trusted($organization, $fingerprint);
            DB::table('android_signer_decisions')->upsert([[
                'organization_id' => $organization, 'fingerprint' => $fingerprint, 'approved' => $approved,
                'decided_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]], ['organization_id', 'fingerprint'], ['approved', 'decided_by', 'updated_at']);
            AuditLogger::log($approved ? 'android_app.signer_approved' : 'android_app.signer_revoked', null, [
                'organization_id' => $organization, 'fingerprint' => $fingerprint, 'previously_trusted' => $previous,
                'reason' => $data['reason'], 'identity_verified' => $approved,
            ]);
        }, 3);

        return $request->expectsJson() ? response()->json(compact('fingerprint', 'approved'))
            : back()->with('status', $approved ? 'APK signer approved.' : 'APK signer revoked.');
    }

    private function authorizeOrg(Request $request, string $organization): void
    {
        abort_unless(config('android_management.enabled') && config('android_management.policies_enabled')
            && config('android_management.enterprise_apps_enabled'), 404);
        abort_unless($request->isSecure(), 403);
        abort_unless($request->user()?->isSuperAdmin() && DB::table('android_management_memberships')
            ->where('organization_id', $organization)->where('user_id', $request->user()->id)->exists(), 404);
    }
}

