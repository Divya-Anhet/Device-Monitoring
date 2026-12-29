<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReassignDeviceRequest;
use App\Http\Requests\Admin\StoreDeviceRequest;
use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\DeviceConsent;
use App\Models\ScreenSession;
use App\Models\SecurityAlert;
use App\Models\DeviceActivity;
use App\Models\DeviceLocation;
use App\Models\Employee;
use App\Models\ManagedApp;
use App\Models\Zone;
use App\Services\AndroidManagementAuthorization;
use App\Services\AuditLogger;
use App\Services\OfflineUnlockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class DeviceController extends Controller
{
    /**
     * Display a listing of registered devices.
     */
    public function index(Request $request): View
    {
        $search = $request->input('search');
        $platform = $request->input('platform');
        $status = $request->input('status');

        $devices = Device::with([
            'employee',
            'remoteSessions' => fn ($q) => $q->whereIn('status', \App\Models\RemoteSession::OPEN_STATUSES)->latest('id'),
        ])
            ->when(filled($search), function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('devices.name', 'like', "%{$search}%")
                        ->orWhere('devices.device_uid', 'like', "%{$search}%")
                        ->orWhereHas('employee', function ($eq) use ($search) {
                            $eq->where('name', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%")
                                ->orWhere('employee_id', 'like', "%{$search}%");
                        });
                });
            })
            ->when(in_array($platform, ['windows', 'android'], true), function ($query) use ($platform) {
                $query->where('devices.platform', $platform);
            })
            ->when(in_array($status, ['pending', 'enrolled', 'revoked'], true), function ($query) use ($status) {
                $query->where('devices.status', $status);
            })
            ->latest('devices.id')
            ->paginate(10)
            ->withQueryString();

        $counts = [
            'total' => Device::count(),
            'enrolled' => Device::where('status', 'enrolled')->count(),
            'pending' => Device::where('status', 'pending')->count(),
            'revoked' => Device::where('status', 'revoked')->count(),
        ];

        return view('admin.devices.index', compact('devices', 'search', 'platform', 'status', 'counts'));
    }

    /**
     * Show the form for provisioning a new device enrollment.
     */
    public function create(Request $request, AndroidManagementAuthorization $authorization): View
    {
        $employees = Employee::where('status', 'active')->orderBy('name')->get();
        $selectedEmployeeId = $request->query('employee_id');

        $zones = Zone::with('locations')->orderBy('name')->get();

        $managementOrganizations = $authorization->organizations($request->user());

        return view('admin.devices.create', compact('employees', 'selectedEmployeeId', 'zones', 'managementOrganizations'));
    }

    /**
     * Store a newly provisioned device and generate secure enrollment token.
     */
    public function store(StoreDeviceRequest $request, AndroidManagementAuthorization $authorization): RedirectResponse
    {
        $fullyManaged = $request->validated('management_mode') === 'fully_managed';
        $plainEnrollmentToken = $fullyManaged ? null
            : 'ENROLL-' . strtoupper(Str::random(4)) . '-' . strtoupper(Str::random(4)) . '-' . strtoupper(Str::random(4));

        $device = DB::transaction(function () use ($request, $plainEnrollmentToken, $fullyManaged, $authorization) {
            $zone = $request->validated('zone_id') ? Zone::findOrFail($request->validated('zone_id')) : null;
            $location = $zone?->locations()->findOrFail($request->validated('location_id'));

            $createdDevice = Device::create([
                'device_uid' => Device::generateUid(),
                'asset_code' => $request->validated('asset_code'),
                'employee_id' => $request->employee_id,
                'name' => $request->name,
                'zone' => $zone?->name ?? $request->validated('zone'),
                'location' => $location?->name ?? $request->validated('location'),
                'platform' => $request->platform,
                'zone_id' => $zone?->id,
                'location_id' => $location?->id,
                'enrollment_token_hash' => $plainEnrollmentToken ? hash('sha256', $plainEnrollmentToken) : null,
                'enrollment_token_expires_at' => $plainEnrollmentToken ? now()->addHours(48) : null,
                'status' => 'pending',
            ]);

            if ($fullyManaged) {
                $authorization->authorize($createdDevice, $request->user(), $request->validated('organization_id'));
            }

            // Track initial assignment history record
            $createdDevice->assignments()->create([
                'employee_id' => $createdDevice->employee_id,
                'previous_employee_id' => null,
                'assigned_by' => auth()->id(),
                'assigned_at' => now(),
                'notes' => 'Initial device provisioning and employee assignment.',
            ]);

            AuditLogger::log('device_provisioned', $createdDevice, [
                'device_uid' => $createdDevice->device_uid,
                'name' => $createdDevice->name,
                'platform' => $createdDevice->platform,
                'employee_id' => $createdDevice->employee_id,
                'zone_id' => $createdDevice->zone_id,
                'location_id' => $createdDevice->location_id,
            ]);

            return $createdDevice;
        });

        if ($fullyManaged) {
            return redirect()->route('admin.devices.android-management', $device)
                ->with('status', 'Device provisioned for Fully Managed Android. Issue its enrollment ticket when the device is ready.');
        }

        return redirect()
            ->route('admin.devices.show', $device)
            ->with([
                'status' => "Device [{$device->device_uid}] provisioned successfully. Share the enrollment token with the employee or agent installer.",
                'plain_enrollment_token' => $plainEnrollmentToken,
            ]);
    }

    /**
     * Display the specified device details.
     */
    public function show(Request $request, Device $device, AndroidManagementAuthorization $authorization): View
    {
        $device->load([
            'employee',
            'adminLocker',
            'assignedZone',
            'assignedLocation',
            'assignments.employee',
            'assignments.previousEmployee',
            'assignments.assigner',
            'installedApplications',
        ]);

        $activeEmployees = Employee::where('status', 'active')
            ->where('id', '!=', $device->employee_id)
            ->orderBy('name')
            ->get();

        $liveSnapshot = $this->buildLivePayload($device);
        $managedApps = ManagedApp::whereNull('organization_id')->where('platform', $device->platform)->orderBy('name')->get();
        $latestLocation = DeviceLocation::where('device_id', $device->id)->latest('recorded_at')->first();

        $androidManagement = null;
        $canAuthorizeAndroid = false;
        if (config('android_management.enabled') && $device->platform === 'android') {
            $record = AndroidManagementEnrollment::find($device->id);
            $androidManagement = $record?->permits($request->user()) ? $record : null;
            $canAuthorizeAndroid = ! $record && ! $device->isRevoked() && $authorization->organizations($request->user())->isNotEmpty();
        }

        return view('admin.devices.show', compact(
            'device', 'activeEmployees', 'liveSnapshot', 'managedApps', 'latestLocation', 'androidManagement', 'canAuthorizeAndroid',
        ));
    }

    public function updateAssetCode(Request $request, Device $device): RedirectResponse
    {
        $data = $request->validateWithBag('assetCode', [
            'asset_code' => ['present', 'nullable', 'string', 'max:50', Rule::unique('devices', 'asset_code')->ignore($device)],
        ]);

        DB::transaction(function () use ($device, $data) {
            $device->update($data);
            AuditLogger::log('device_asset_code_updated', $device, $data);
        });

        return redirect()->route('admin.devices.show', $device)->with('status', 'Asset code updated.');
    }

    /**
     * Return live telemetry and current activity snapshot as JSON for polling.
     */
    public function live(Device $device): JsonResponse
    {
        return response()->json($this->buildLivePayload($device));
    }

    /**
     * Build current activity summary from latest app_focus / idle_start / idle_end row.
     */
    protected function buildCurrentActivityPayload(Device $device): ?array
    {
        if ($device->platform === 'windows') {
            $foreground = $device->capabilities['windows_foreground'] ?? null;
            $maxAge = max(15, (int) config('monitoring.platform.windows.heartbeat_interval', 5) * 3);
            if (! $foreground || ! $device->isOnline() || $device->locked_state || $device->admin_locked
                || \Illuminate\Support\Carbon::parse($foreground['received_at'])->lt(now()->subSeconds($maxAge))) {
                return null;
            }

            $startedAt = \Illuminate\Support\Carbon::parse($foreground['started_at'])->timezone(config('app.timezone', 'UTC'));

            return [
                'app_name' => $foreground['app_name'],
                'window_title' => filled($foreground['window_title'] ?? null) ? Str::limit($foreground['window_title'], 80) : null,
                'started_at' => $startedAt->toIso8601String(),
                'started_at_formatted' => $startedAt->format('M d, Y H:i:s'),
                'started_at_human' => $startedAt->diffForHumans(),
                'status' => 'Active',
            ];
        }

        $latest = DeviceActivity::where('device_id', $device->id)
            ->whereIn('type', ['app_focus', 'idle_start', 'idle_end'])
            ->latest('started_at')
            ->latest('id')
            ->first();

        if (! $latest) {
            return null;
        }

        $status = $latest->type === 'idle_start' ? 'Idle' : 'Active';

        $appName = $latest->app_name;
        $windowTitle = $latest->window_title;

        if ($latest->type !== 'app_focus') {
            $lastFocus = DeviceActivity::where('device_id', $device->id)
                ->where('type', 'app_focus')
                ->excludeSystemProcesses()
                ->latest('started_at')
                ->latest('id')
                ->first();

            $appName = $lastFocus?->app_name ?? ($status === 'Idle' ? 'System Idle' : 'Active Session');
            $windowTitle = $lastFocus?->window_title;
        }

        $timezone = config('app.timezone', 'UTC');

        return [
            'app_name' => $appName ?: 'Unknown App',
            'window_title' => $windowTitle ? Str::limit($windowTitle, 80) : null,
            'started_at' => $latest->started_at?->copy()->timezone($timezone)->toIso8601String(),
            'started_at_formatted' => $latest->started_at?->copy()->timezone($timezone)->format('M d, Y H:i:s'),
            'started_at_human' => $latest->started_at?->diffForHumans(),
            'status' => $status,
        ];
    }

    /**
     * Build live JSON payload for device detail polling and initial SSR hydration.
     */
    protected function buildLivePayload(Device $device): array
    {
        $isOnline = $device->isOnline();
        $status = ! $isOnline
            ? 'Offline'
            : ($device->locked_state ? 'Locked' : 'Online');

        $lastSeenSecondsAgo = $device->last_seen_at
            ? (int) abs(now()->getTimestamp() - $device->last_seen_at->getTimestamp())
            : null;

        $device->loadMissing('adminLocker');
        $latestCommand = $device->commands()->latest('id')->first();
        $latestSession = $device->screenSessions()->with('requester')->latest('id')->first();
        $visibleSession = null;
        if ($latestSession) {
            $isRecentTerminal = in_array($latestSession->status, ['denied', 'expired'], true)
                && ($latestSession->ended_at ?? $latestSession->updated_at)?->isAfter(now()->subMinutes(5));

            if ($latestSession->isOpen() || $isRecentTerminal) {
                $visibleSession = [
                    'id' => $latestSession->id,
                    'status' => $latestSession->clientStatus(),
                    'status_label' => $latestSession->status_label,
                    'end_reason' => $latestSession->end_reason,
                    'frame_count' => (int) $latestSession->frame_count,
                    'requested_by_name' => $latestSession->requester?->name,
                    'viewer_url' => route('admin.screen-sessions.show', $latestSession),
                ];
            }
        }

        $latestRemoteSession = $device->remoteSessions()->with('admin')->latest('id')->first();
        $visibleRemoteSession = null;
        if ($latestRemoteSession) {
            $isRecentRemoteTerminal = in_array($latestRemoteSession->status, ['denied', 'timeout', 'failed'], true)
                && ($latestRemoteSession->ended_at ?? $latestRemoteSession->updated_at)?->isAfter(now()->subMinutes(5));

            if ($latestRemoteSession->isOpen() || $isRecentRemoteTerminal) {
                $visibleRemoteSession = app(RemoteSessionController::class)->buildStatusPayload($latestRemoteSession);
            }
        }

        $currentApp = $this->buildCurrentActivityPayload($device);
        $timezone = config('app.timezone', 'UTC');

        return [
            'status' => $status,
            'is_online' => $isOnline,
            'is_long_offline' => $device->isLongOffline(),
            'locked_state' => (bool) $device->locked_state,
            'admin_locked' => (bool) $device->admin_locked,
            'admin_locked_at' => $device->admin_locked_at?->copy()->timezone($timezone)->toIso8601String(),
            'admin_locked_at_formatted' => $device->admin_locked_at?->copy()->timezone($timezone)->format('M d, Y H:i'),
            'admin_locked_by_name' => $device->adminLocker?->name,
            'screen_session' => $visibleSession,
            'restart_available' => $device->supportsRestart(),
            'screen_view_available' => $device->reportedScreenView()
                && ($device->platform !== 'android' || \App\Models\DeviceSupportConsent::currentFor($device) !== null),
            'remote_control_available' => $device->reportedRemoteControl() || \App\Services\RemoteSupport::unavailableReason($device) === null,
            'remote_session' => $visibleRemoteSession,
            'tamper_protection' => $device->capabilities['tamper_protection'] ?? 'limited',
            'device_owner' => (bool) ($device->capabilities['device_owner'] ?? false),
            'consent_valid' => $device->hasValidConsent('remote_control'),
            'extension_policy_enforced' => (bool) ($device->capabilities['extension_policy_enforced'] ?? false),
            'latest_command' => $latestCommand ? [
                'id' => $latestCommand->id,
                'type' => $latestCommand->type,
                'type_label' => $latestCommand->type_label,
                'status' => $latestCommand->status,
                'result_message' => $latestCommand->result_message,
                'created_at_human' => $latestCommand->created_at?->diffForHumans(),
            ] : null,
            'last_seen_seconds_ago' => $lastSeenSecondsAgo,
            'last_seen_human' => $device->last_seen_at?->diffForHumans(),
            'last_seen_formatted' => $device->last_seen_at?->copy()->timezone($timezone)->format('M d, Y H:i:s'),
            'battery' => [
                'level' => $device->battery_level,
                'status' => $device->battery_status,
            ],
            'ram' => [
                'total' => $device->ram_total,
                'used' => $device->ram_used,
            ],
            'storage' => [
                'total' => $device->storage_total,
                'used' => $device->storage_used,
            ],
            'current_app' => $currentApp,
            'idle_state' => $currentApp['status'] ?? null,
        ];
    }

    /**
     * Reassign an active or pending device to another active employee.
     */
    public function reassign(ReassignDeviceRequest $request, Device $device): RedirectResponse
    {
        if ($device->isRevoked()) {
            return back()->with('error', 'Cannot reassign a revoked device. Re-enroll the device first.');
        }

        $newEmployee = Employee::findOrFail($request->employee_id);

        if (! $newEmployee->isActive()) {
            return back()->withErrors(['employee_id' => 'The selected employee is not active and cannot be assigned a device.']);
        }

        DB::transaction(function () use ($device, $newEmployee, $request) {
            $device = Device::whereKey($device->id)->lockForUpdate()->firstOrFail();
            $previousEmployeeId = $device->employee_id;

            // End any currently active assignment record
            $device->assignments()
                ->whereNull('ended_at')
                ->update(['ended_at' => now()]);

            // Update the device record to point to the new employee
            $device->update(['employee_id' => $newEmployee->id, 'browser_token_hash' => null]);

            // Create new assignment record in history
            $device->assignments()->create([
                'employee_id' => $newEmployee->id,
                'previous_employee_id' => $previousEmployeeId,
                'assigned_by' => auth()->id(),
                'assigned_at' => now(),
                'notes' => $request->notes ?: 'Device reassigned by administrator.',
            ]);

            if ($device->platform === 'android') {
                $device->screenSessions()->whereIn('status', ['requested', 'active'])->lockForUpdate()->get()
                    ->each(function (ScreenSession $session) use ($device) {
                        $session->closeSession('ended', 'approval_scope_changed');
                        AuditLogger::log('screen.end', $session, [
                            'device_id' => $device->id,
                            'reason' => 'approval_scope_changed',
                        ]);
                    });
            }

            AuditLogger::log('device_reassigned', $device, [
                'device_uid' => $device->device_uid,
                'previous_employee_id' => $previousEmployeeId,
                'new_employee_id' => $newEmployee->id,
            ]);
        });

        return back()->with('status', "Device [{$device->device_uid}] successfully reassigned to {$newEmployee->name}.");
    }

    /**
     * Generate a one-time 8-digit offline unlock response code for an administrator.
     * Never logs the device secret or generated code.
     */
    public function offlineUnlockCode(Request $request, Device $device): JsonResponse
    {
        $validated = $request->validate([
            'challenge' => ['required', 'string', 'min:4', 'max:64'],
        ]);

        if (! $device->isEnrolled() || blank($device->device_secret)) {
            return response()->json([
                'message' => 'Offline unlock code is unavailable because this device is not enrolled with a device secret.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $challenge = trim($validated['challenge']);
        $code = OfflineUnlockService::generateCode($challenge, $device->device_secret);

        AuditLogger::log('device.offline_unlock_code', $device, [
            'device_id' => $device->id,
            'device_uid' => $device->device_uid,
            'admin_name' => auth()->user()?->name,
        ]);

        return response()->json([
            'device_uid' => $device->device_uid,
            'challenge' => $challenge,
            'code' => $code,
        ], Response::HTTP_OK);
    }

    /**
     * Revoke an enrolled or pending device.
     */
    public function revoke(Device $device): RedirectResponse
    {
        DB::transaction(function () use ($device) {
            $current = Device::lockForUpdate()->findOrFail($device->id);
            $management = AndroidManagementEnrollment::find($current->id);
            if ($management) {
                abort_unless($management->permits(auth()->user()), 404);
                $management->update([
                    'state' => $management->isStandardMonitoring() ? $management->state : 'revoked', 'ticket_hash' => null, 'ticket_expires_at' => null, 'ticket_issued_by' => null,
                ]);
            }
            $current->update([
                'status' => 'revoked',
                'hardware_uuid' => null,
                'api_token_hash' => null,
                'browser_token_hash' => null,
                'device_secret' => null,
                'enrollment_token_hash' => null,
                'enrollment_token_expires_at' => null,
            ]);

            AuditLogger::log('device_revoked', $current, [
                'device_uid' => $current->device_uid,
                'name' => $current->name,
            ]);
        });

        return back()->with('status', "Device [{$device->device_uid}] has been revoked. All agent authentication credentials have been invalidated.");
    }

    /**
     * Reset enrollment credentials for a pending, enrolled, or revoked device while preserving history.
     * Active/pending devices keep their hardware_uuid binding; revoked devices already have hardware_uuid cleared.
     */
    public function resetEnrollment(Device $device): RedirectResponse
    {
        [$plainEnrollmentToken, $previousStatus] = DB::transaction(function () use ($device) {
            $current = Device::lockForUpdate()->findOrFail($device->id);
            $management = AndroidManagementEnrollment::find($current->id);
            if ($management) {
                abort_unless($management->permits(auth()->user()), 404);
                if (! $management->isStandardMonitoring()) {
                    return [null, $current->status];
                }
            }
            $previousStatus = $current->status;
            $code = $current->issueStandardEnrollmentCode();
            AuditLogger::log('device_enrollment_reset', $current, [
                'device_uid' => $current->device_uid,
                'name' => $current->name,
                'previous_status' => $previousStatus,
            ]);

            return [$code, $previousStatus];
        }, 3);

        if ($plainEnrollmentToken === null) {
            return redirect()->route('admin.devices.android-management', $device)
                ->with('status', 'Issue a management ticket to recover this device.');
        }

        $statusMessage = $previousStatus === 'revoked'
            ? "Re-enrollment prepared for revoked device [{$device->device_uid}]. Share the new 48h enrollment token."
            : "Enrollment reset for [{$device->device_uid}]. Existing agent access has been invalidated; share the new 48h enrollment token.";

        return redirect()
            ->route('admin.devices.show', $device)
            ->with([
                'status' => $statusMessage,
                'plain_enrollment_token' => $plainEnrollmentToken,
            ]);
    }

    /**
     * Acknowledge an agent uninstall alert on the dashboard.
     */
    public function acknowledgeUninstall(Device $device): RedirectResponse
    {
        $device->update([
            'uninstall_acknowledged_at' => now(),
        ]);

        return back()->with('status', "Uninstall alert acknowledged for [{$device->device_uid}].");
    }

    /**
     * Revoke a device consent so per-session approval is required again.
     */
    public function revokeConsent(DeviceConsent $deviceConsent): RedirectResponse
    {
        if ($deviceConsent->revoked_at === null) {
            $deviceConsent->update(['revoked_at' => now()]);
            $deviceConsent->loadMissing('device');

            AuditLogger::log('consent.revoked', $deviceConsent->device, [
                'consent_id' => $deviceConsent->id,
                'consent_type' => $deviceConsent->consent_type,
                'version' => $deviceConsent->version,
                'admin_name' => auth()->user()?->name,
            ]);
        }

        return back()->with('status', 'Consent revoked. Per-session approval will be required for future sessions.');
    }

    /**
     * Acknowledge a tamper/security alert.
     */
    public function acknowledgeSecurityAlert(SecurityAlert $securityAlert): RedirectResponse
    {
        if ($securityAlert->acknowledged_at === null) {
            $securityAlert->update([
                'acknowledged_at' => now(),
                'acknowledged_by' => auth()->id(),
            ]);
            $securityAlert->loadMissing('device');

            AuditLogger::log('tamper.acknowledged', $securityAlert->device, [
                'alert_id' => $securityAlert->id,
                'alert_type' => $securityAlert->alert_type,
                'admin_name' => auth()->user()?->name,
            ]);
        }

        return back()->with('status', 'Security alert acknowledged.');
    }
}
