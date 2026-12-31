<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\DashboardTime;
use App\Models\AndroidManagementEnrollment;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceActivity;
use App\Models\DeviceCommand;
use App\Models\DeviceConsent;
use App\Models\DeviceStatusLog;
use App\Models\Employee;
use App\Models\RemoteSession;
use App\Models\ScreenSession;
use App\Models\SecurityAlert;
use App\Services\AndroidPolicySync;
use App\Services\CsvExportService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    /**
     * Compute display duration_seconds for login/logout and lock/unlock rows
     * without modifying stored database rows.
     */
    protected function attachSessionDurations(Collection $records): void
    {
        $openLocks = $records->filter(
            fn (DeviceActivity $rec) => $rec->type === 'lock' && $rec->ended_at === null && $rec->started_at !== null
        );

        $unlocksByDevice = collect();
        if ($openLocks->isNotEmpty()) {
            $deviceIds = $openLocks->pluck('device_id')->unique()->values();
            $minStartedAt = $openLocks->min('started_at');

            $unlocksByDevice = DeviceActivity::whereIn('device_id', $deviceIds)
                ->where('type', 'unlock')
                ->where('started_at', '>=', $minStartedAt)
                ->orderBy('started_at')
                ->orderBy('id')
                ->get(['id', 'device_id', 'started_at'])
                ->groupBy('device_id');
        }

        foreach ($records as $rec) {
            if ($rec->ended_at !== null && $rec->started_at !== null) {
                $rec->computed_duration_seconds = (int) abs($rec->ended_at->getTimestamp() - $rec->started_at->getTimestamp());
                continue;
            }

            if ($rec->type === 'lock' && $rec->started_at !== null) {
                $deviceUnlocks = $unlocksByDevice->get($rec->device_id, collect());
                $nextUnlock = $deviceUnlocks->first(function (DeviceActivity $unlock) use ($rec) {
                    if ($unlock->started_at->greaterThan($rec->started_at)) {
                        return true;
                    }

                    return $unlock->started_at->equalTo($rec->started_at) && $unlock->id > $rec->id;
                });

                $rec->computed_duration_seconds = $nextUnlock
                    ? (int) abs($nextUnlock->started_at->getTimestamp() - $rec->started_at->getTimestamp())
                    : null;
                continue;
            }

            $rec->computed_duration_seconds = null;
        }
    }

    /**
     * Report 1: Login / Logout / Lock / Unlock sessions.
     */
    public function loginLogout(Request $request): View|StreamedResponse
    {
        $devices = Device::orderBy('name')->get();
        $employees = Employee::orderBy('name')->get();

        $query = DeviceActivity::with(['device.employee'])
            ->whereIn('type', ['login', 'logout', 'lock', 'unlock'])
            ->when($request->filled('device_id'), fn ($q) => $q->where('device_id', $request->device_id))
            ->when($request->filled('employee_id'), function ($q) use ($request) {
                $q->whereHas('device', fn ($dq) => $dq->where('employee_id', $request->employee_id));
            })
            ->when($request->filled('start_date'), fn ($q) => $q->where('started_at', '>=', DashboardTime::dateBoundary($request->start_date)))
            ->when($request->filled('end_date'), fn ($q) => $q->where('started_at', '<', DashboardTime::dateBoundary($request->end_date, nextDay: true)))
            ->latest('started_at')
            ->latest('id');

        if ($request->input('export') === 'csv') {
            return CsvExportService::stream(
                'login_logout_report_' . now()->format('Ymd_His') . '.csv',
                ['ID', 'Device Name', 'Device UID', 'Employee', 'Event Type', 'Device User', 'Started At', 'Ended At', 'Duration'],
                function ($writer) use ($query) {
                    $query->chunk(500, function ($records) use ($writer) {
                        $this->attachSessionDurations($records);
                        foreach ($records as $item) {
                            $writer([
                                $item->id,
                                $item->device?->name,
                                $item->device?->device_uid,
                                $item->device?->employee?->name ?? 'Unassigned',
                                ucfirst($item->type),
                                $item->windows_username,
                                $item->started_at?->toIso8601String(),
                                $item->ended_at?->toIso8601String(),
                                DeviceActivity::formatDurationHms($item->computed_duration_seconds),
                            ]);
                        }
                    });
                }
            );
        }

        $records = $query->paginate(20)->withQueryString();
        $this->attachSessionDurations($records->getCollection());

        return view('admin.reports.login-logout', compact('records', 'devices', 'employees'));
    }

    /**
     * Report 2: Aggregated duration per app per device/employee from app_focus.
     */
    public function appUsage(Request $request): View|StreamedResponse
    {
        $devices = Device::orderBy('name')->get();
        $employees = Employee::orderBy('name')->get();

        $start = $request->filled('start_date') ? DashboardTime::dateBoundary($request->start_date) : null;
        $end = $request->filled('end_date') ? DashboardTime::dateBoundary($request->end_date, nextDay: true) : null;
        $driver = DB::getDriverName();
        $least = $driver === 'sqlite' ? 'MIN' : 'LEAST';
        $greatest = $driver === 'sqlite' ? 'MAX' : 'GREATEST';

        $focus = DeviceActivity::query()
            ->join('devices as usage_device', 'usage_device.id', '=', 'device_activities.device_id')
            ->select('device_activities.device_id', 'app_name', 'process_name', 'started_at', 'ended_at', 'duration_seconds', 'usage_device.platform')
            ->selectRaw("CASE WHEN usage_device.platform = 'windows' AND EXISTS (
                SELECT 1 FROM device_assignments WHERE device_id = device_activities.device_id
            ) THEN (
                SELECT assignment.employee_id FROM device_assignments AS assignment
                WHERE assignment.device_id = device_activities.device_id
                    AND assignment.assigned_at <= device_activities.started_at
                    AND (assignment.ended_at IS NULL OR assignment.ended_at > device_activities.started_at)
                ORDER BY assignment.assigned_at DESC, assignment.id DESC LIMIT 1
            ) ELSE usage_device.employee_id END AS usage_employee_id")
            ->selectRaw('LEAD(started_at) OVER (PARTITION BY device_activities.device_id ORDER BY started_at, device_activities.id) AS next_started_at')
            ->where('type', 'app_focus')
            ->whereNotNull('app_name')
            ->where(fn ($q) => $q->where('usage_device.platform', 'android')->orWhereNotNull('ended_at'))
            ->excludeSystemProcesses()
            ->when($request->filled('device_id'), fn ($q) => $q->where('device_activities.device_id', $request->device_id));

        $windowsEnd = "$least(ended_at, COALESCE(next_started_at, ended_at))";
        $intervals = DB::query()->fromSub($focus->toBase(), 'focus_intervals')
            ->select('device_id', 'app_name', 'process_name', 'platform', 'duration_seconds', 'usage_employee_id')
            ->selectRaw($start ? "$greatest(started_at, ?) AS usage_start" : 'started_at AS usage_start', $start ? [$start] : [])
            ->selectRaw($end ? "$least($windowsEnd, ?) AS usage_end" : "$windowsEnd AS usage_end", $end ? [$end] : [])
            ->when($start, fn ($q) => $q->where(fn ($q) => $q
                ->where('started_at', '>=', $start)
                ->orWhere(fn ($q) => $q->where('platform', 'windows')->where('ended_at', '>', $start))))
            ->when($end, fn ($q) => $q->where('started_at', '<', $end))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('usage_employee_id', $request->integer('employee_id')));

        $elapsed = match ($driver) {
            'sqlite' => "strftime('%s', usage_end) - strftime('%s', usage_start)",
            'pgsql' => 'EXTRACT(EPOCH FROM (CAST(usage_end AS timestamp) - CAST(usage_start AS timestamp)))',
            default => 'TIMESTAMPDIFF(SECOND, usage_start, usage_end)',
        };

        $query = DeviceActivity::withoutGlobalScopes()
            ->fromSub($intervals, 'usage_intervals')
            ->with(['device', 'usageEmployee'])
            ->select('device_id', 'app_name', 'process_name', 'usage_employee_id')
            ->selectRaw("SUM(CASE WHEN platform = 'windows' THEN $elapsed ELSE COALESCE(duration_seconds, 0) END) AS total_duration_seconds")
            ->selectRaw('COUNT(*) AS focus_count')
            ->where(fn ($q) => $q->where('platform', 'android')->orWhereColumn('usage_end', '>', 'usage_start'))
            ->groupBy('device_id', 'app_name', 'process_name', 'usage_employee_id')
            ->orderByDesc('total_duration_seconds')->orderBy('device_id')->orderBy('app_name')->orderBy('process_name')->orderBy('usage_employee_id');

        if ($request->input('export') === 'csv') {
            return CsvExportService::stream(
                'app_usage_report_' . now()->format('Ymd_His') . '.csv',
                ['Device Name', 'Device UID', 'Employee', 'Application Name', 'Process Name', 'Total Duration (seconds)', 'Focus Count'],
                function ($writer) use ($query) {
                    $query->chunk(500, function ($records) use ($writer) {
                        foreach ($records as $item) {
                            $writer([
                                $item->device?->name,
                                $item->device?->device_uid,
                                $item->usageEmployee?->name ?? 'Unassigned',
                                $item->app_name,
                                DeviceActivity::formatProcessName($item->process_name, $item->device?->platform),
                                $item->total_duration_seconds ?? 0,
                                $item->focus_count ?? 0,
                            ]);
                        }
                    });
                }
            );
        }

        $records = $query->paginate(20)->withQueryString();

        return view('admin.reports.app-usage', compact('records', 'devices', 'employees'));
    }

    /**
     * Report 3: Online / Offline history.
     */
    public function onlineOffline(Request $request): View|StreamedResponse
    {
        $devices = Device::orderBy('name')->get();
        $employees = Employee::orderBy('name')->get();

        $query = DeviceStatusLog::with(['device.employee'])
            ->when($request->filled('device_id'), fn ($q) => $q->where('device_id', $request->device_id))
            ->when($request->filled('employee_id'), function ($q) use ($request) {
                $q->whereHas('device', fn ($dq) => $dq->where('employee_id', $request->employee_id));
            })
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('start_date'), fn ($q) => $q->where('changed_at', '>=', DashboardTime::dateBoundary($request->start_date)))
            ->when($request->filled('end_date'), fn ($q) => $q->where('changed_at', '<', DashboardTime::dateBoundary($request->end_date, nextDay: true)))
            ->latest('changed_at');

        if ($request->input('export') === 'csv') {
            return CsvExportService::stream(
                'online_offline_report_' . now()->format('Ymd_His') . '.csv',
                ['ID', 'Device Name', 'Device UID', 'Employee', 'Status', 'Changed At'],
                function ($writer) use ($query) {
                    $query->chunk(500, function ($records) use ($writer) {
                        foreach ($records as $item) {
                            $writer([
                                $item->id,
                                $item->device?->name,
                                $item->device?->device_uid,
                                $item->device?->employee?->name ?? 'Unassigned',
                                ucfirst($item->status),
                                $item->changed_at?->toIso8601String(),
                            ]);
                        }
                    });
                }
            );
        }

        $records = $query->paginate(20)->withQueryString();

        return view('admin.reports.online-offline', compact('records', 'devices', 'employees'));
    }

    /**
     * Report 4: Command history.
     */
    public function commandHistory(Request $request): View|StreamedResponse
    {
        $devices = Device::orderBy('name')->get();
        $employees = Employee::orderBy('name')->get();

        $query = DeviceCommand::with(['device.employee', 'issuer'])
            ->when($request->filled('device_id'), fn ($q) => $q->where('device_id', $request->device_id))
            ->when($request->filled('employee_id'), function ($q) use ($request) {
                $q->whereHas('device', fn ($dq) => $dq->where('employee_id', $request->employee_id));
            })
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('start_date'), fn ($q) => $q->where('created_at', '>=', DashboardTime::dateBoundary($request->start_date)))
            ->when($request->filled('end_date'), fn ($q) => $q->where('created_at', '<', DashboardTime::dateBoundary($request->end_date, nextDay: true)))
            ->latest('created_at');

        if ($request->input('export') === 'csv') {
            return CsvExportService::stream(
                'command_history_report_' . now()->format('Ymd_His') . '.csv',
                ['ID', 'Device Name', 'Device UID', 'Employee', 'Command Type', 'Status', 'Issued By', 'Sent At', 'Completed At', 'Result Message', 'Created At'],
                function ($writer) use ($query) {
                    $query->chunk(500, function ($records) use ($writer) {
                        foreach ($records as $item) {
                            $writer([
                                $item->id,
                                $item->device?->name,
                                $item->device?->device_uid,
                                $item->device?->employee?->name ?? 'Unassigned',
                                $item->type_label,
                                ucfirst($item->status),
                                $item->issuer?->name ?? 'System',
                                $item->sent_at?->toIso8601String(),
                                $item->completed_at?->toIso8601String(),
                                $item->result_message,
                                $item->created_at?->toIso8601String(),
                            ]);
                        }
                    });
                }
            );
        }

        $records = $query->paginate(20)->withQueryString();

        return view('admin.reports.command-history', compact('records', 'devices', 'employees'));
    }

    /**
     * Report 5: Authorized Screen Viewing Sessions.
     */
    public function screenSessions(Request $request): View|StreamedResponse
    {
        $devices = Device::orderBy('name')->get();
        $employees = Employee::orderBy('name')->get();
        $timezone = config('app.timezone', 'UTC');

        $query = ScreenSession::with(['device.employee', 'requester'])
            ->when($request->filled('device_id'), fn ($q) => $q->where('device_id', $request->device_id))
            ->when($request->filled('employee_id'), function ($q) use ($request) {
                $q->whereHas('device', fn ($dq) => $dq->where('employee_id', $request->employee_id));
            })
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('start_date'), fn ($q) => $q->where('requested_at', '>=', DashboardTime::dateBoundary($request->start_date)))
            ->when($request->filled('end_date'), fn ($q) => $q->where('requested_at', '<', DashboardTime::dateBoundary($request->end_date, nextDay: true)))
            ->latest('requested_at')
            ->latest('id');

        if ($request->input('export') === 'csv') {
            return CsvExportService::stream(
                'screen_sessions_report_' . now()->format('Ymd_His') . '.csv',
                ['ID', 'Device Name', 'Device UID', 'Employee', 'Admin', 'Requested At', 'Duration', 'Frames', 'Status', 'End Reason'],
                function ($writer) use ($query, $timezone) {
                    $query->chunk(500, function ($records) use ($writer, $timezone) {
                        foreach ($records as $item) {
                            $writer([
                                $item->id,
                                $item->device?->name,
                                $item->device?->device_uid,
                                $item->device?->employee?->name ?? 'Unassigned',
                                $item->requester?->name ?? 'System',
                                $item->requested_at?->copy()->timezone($timezone)->toIso8601String(),
                                DeviceActivity::formatDurationHms($item->durationSeconds()),
                                $item->frame_count ?? 0,
                                $item->status_label,
                                $item->end_reason_label ?? '—',
                            ]);
                        }
                    });
                }
            );
        }

        $records = $query->paginate(20)->withQueryString();

        return view('admin.reports.screen-sessions', compact('records', 'devices', 'employees'));
    }

    /**
     * Report 6: Android Remote Control Sessions (RustDesk).
     */
    public function remoteSessions(Request $request): View|StreamedResponse
    {
        $devices = Device::where('platform', 'android')->orderBy('name')->get();
        $employees = Employee::orderBy('name')->get();
        $timezone = config('app.timezone', 'UTC');

        $query = RemoteSession::with(['device.employee', 'admin'])
            ->when($request->filled('device_id'), fn ($q) => $q->where('device_id', $request->device_id))
            ->when($request->filled('employee_id'), function ($q) use ($request) {
                $q->whereHas('device', fn ($dq) => $dq->where('employee_id', $request->employee_id));
            })
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('start_date'), fn ($q) => $q->where('requested_at', '>=', DashboardTime::dateBoundary($request->start_date)))
            ->when($request->filled('end_date'), fn ($q) => $q->where('requested_at', '<', DashboardTime::dateBoundary($request->end_date, nextDay: true)))
            ->latest('requested_at')
            ->latest('id');

        if ($request->input('export') === 'csv') {
            return CsvExportService::stream(
                'remote_sessions_report_' . now()->format('Ymd_His') . '.csv',
                ['ID', 'Device Name', 'Device UID', 'Employee', 'Admin', 'RustDesk ID', 'Requested At', 'Approved At', 'Ended At', 'Duration', 'Status'],
                function ($writer) use ($query, $timezone) {
                    $query->chunk(500, function ($records) use ($writer, $timezone) {
                        foreach ($records as $item) {
                            $dur = $item->durationSeconds();
                            $writer([
                                $item->id,
                                $item->device?->name,
                                $item->device?->device_uid,
                                $item->device?->employee?->name ?? 'Unassigned',
                                $item->admin?->name ?? 'System',
                                $item->rustdesk_id ?? '—',
                                $item->requested_at?->copy()->timezone($timezone)->toIso8601String(),
                                $item->approved_at?->copy()->timezone($timezone)->toIso8601String(),
                                $item->ended_at?->copy()->timezone($timezone)->toIso8601String(),
                                $dur !== null ? DeviceActivity::formatDurationHms($dur) : '—',
                                $item->status_label,
                            ]);
                        }
                    });
                }
            );
        }

        $records = $query->paginate(20)->withQueryString();

        return view('admin.reports.remote-sessions', compact('records', 'devices', 'employees'));
    }

    /**
     * Report 7: Employee One-Time Consents.
     */
    public function consents(Request $request): View|StreamedResponse
    {
        $devices = Device::orderBy('name')->get();
        $employees = Employee::orderBy('name')->get();
        $timezone = config('app.timezone', 'UTC');

        $query = DeviceConsent::with(['device', 'employee'])
            ->when($request->filled('device_id'), fn ($q) => $q->where('device_id', $request->device_id))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->employee_id))
            ->when($request->filled('consent_type'), fn ($q) => $q->where('consent_type', $request->consent_type))
            ->latest('accepted_at')
            ->latest('id');

        if ($request->input('export') === 'csv') {
            return CsvExportService::stream(
                'device_consents_report_' . now()->format('Ymd_His') . '.csv',
                ['ID', 'Device', 'Device UID', 'Employee', 'Type', 'Version', 'Accepted At', 'IP', 'Revoked At'],
                function ($writer) use ($query, $timezone) {
                    $query->chunk(500, function ($records) use ($writer, $timezone) {
                        foreach ($records as $item) {
                            $writer([
                                $item->id,
                                $item->device?->name,
                                $item->device?->device_uid,
                                $item->employee?->name ?? 'Unassigned',
                                DeviceConsent::TYPES[$item->consent_type] ?? $item->consent_type,
                                $item->version,
                                $item->accepted_at?->copy()->timezone($timezone)->toIso8601String(),
                                $item->ip,
                                $item->revoked_at?->copy()->timezone($timezone)->toIso8601String() ?? 'Active',
                            ]);
                        }
                    });
                }
            );
        }

        $records = $query->paginate(20)->withQueryString();

        return view('admin.reports.consents', compact('records', 'devices', 'employees'));
    }

    /**
     * Report 8: Tamper & Security Alerts.
     */
    public function tamperAlerts(Request $request): View|StreamedResponse
    {
        $devices = Device::orderBy('name')->get();
        $timezone = config('app.timezone', 'UTC');

        $query = SecurityAlert::with(['device.employee', 'acknowledger'])
            ->when($request->filled('device_id'), fn ($q) => $q->where('device_id', $request->device_id))
            ->when($request->filled('alert_type'), fn ($q) => $q->where('alert_type', $request->alert_type))
            ->when($request->filled('state'), function ($q) use ($request) {
                if ($request->state === 'open') {
                    $q->whereNull('acknowledged_at')->whereNull('resolved_at');
                } elseif ($request->state === 'acknowledged') {
                    $q->whereNotNull('acknowledged_at')->whereNull('resolved_at');
                } elseif ($request->state === 'resolved') {
                    $q->whereNotNull('resolved_at');
                }
            })
            ->latest('detected_at')
            ->latest('id');

        if ($request->input('export') === 'csv') {
            return CsvExportService::stream(
                'tamper_alerts_report_' . now()->format('Ymd_His') . '.csv',
                ['ID', 'Device', 'Device UID', 'Type', 'Severity', 'Message', 'Detected At', 'Acknowledged At', 'Acknowledged By', 'Resolved At'],
                function ($writer) use ($query, $timezone) {
                    $query->chunk(500, function ($records) use ($writer, $timezone) {
                        foreach ($records as $item) {
                            $writer([
                                $item->id,
                                $item->device?->name,
                                $item->device?->device_uid,
                                SecurityAlert::TYPE_LABELS[$item->alert_type] ?? $item->alert_type,
                                ucfirst($item->severity),
                                $item->message,
                                $item->detected_at?->copy()->timezone($timezone)->toIso8601String(),
                                $item->acknowledged_at?->copy()->timezone($timezone)->toIso8601String() ?? '',
                                $item->acknowledger?->name ?? '—',
                                $item->resolved_at?->copy()->timezone($timezone)->toIso8601String() ?? '',
                            ]);
                        }
                    });
                }
            );
        }

        $records = $query->paginate(20)->withQueryString();

        return view('admin.reports.tamper-alerts', compact('records', 'devices'));
    }

    /**
     * Report 9: Device-wise Activity Report (with date filter and CSV export).
     */
    public function deviceActivity(Request $request): View|StreamedResponse
    {
        $devices = Device::orderBy('name')->get();
        $timezone = config('app.timezone', 'UTC');

        $query = DeviceActivity::with(['device.employee'])
            ->when($request->filled('device_id'), fn ($q) => $q->where('device_id', $request->device_id))
            ->when($request->filled('from'), fn ($q) => $q->where('started_at', '>=', DashboardTime::dateBoundary($request->from)))
            ->when($request->filled('to'), fn ($q) => $q->where('started_at', '<', DashboardTime::dateBoundary($request->to, nextDay: true)))
            ->latest('started_at')
            ->latest('id');

        if ($request->input('export') === 'csv') {
            return CsvExportService::stream(
                'device_activity_report_' . now()->format('Ymd_His') . '.csv',
                ['Device', 'Device UID', 'Platform', 'Employee', 'Type', 'App / Event', 'Window Title', 'Duration (s)', 'Started At'],
                function ($writer) use ($query, $timezone) {
                    $query->chunk(500, function ($records) use ($writer, $timezone) {
                        foreach ($records as $item) {
                            $writer([
                                $item->device?->name,
                                $item->device?->device_uid,
                                $item->device?->platform,
                                $item->device?->employee?->name,
                                $item->type,
                                $item->app_name ?? $item->type,
                                $item->window_title,
                                $item->duration_seconds ?? 0,
                                $item->started_at?->copy()->timezone($timezone)->toIso8601String(),
                            ]);
                        }
                    });
                }
            );
        }

        $records = $query->paginate(20)->withQueryString();

        return view('admin.reports.device-activity', compact('records', 'devices'));
    }

    /**
     * Report 10: Employee-wise Activity Report (with date filter and CSV export).
     */
    public function employeeActivity(Request $request): View|StreamedResponse
    {
        $employees = Employee::orderBy('name')->get();
        $timezone = config('app.timezone', 'UTC');

        $query = DeviceActivity::with(['device.employee'])
            ->when($request->filled('employee_id'), fn ($q) => $q->whereHas('device', fn ($d) => $d->where('employee_id', $request->employee_id)))
            ->when($request->filled('from'), fn ($q) => $q->where('started_at', '>=', DashboardTime::dateBoundary($request->from)))
            ->when($request->filled('to'), fn ($q) => $q->where('started_at', '<', DashboardTime::dateBoundary($request->to, nextDay: true)))
            ->latest('started_at')
            ->latest('id');

        if ($request->input('export') === 'csv') {
            return CsvExportService::stream(
                'employee_activity_report_' . now()->format('Ymd_His') . '.csv',
                ['Employee', 'Windows Username', 'Device', 'Device UID', 'Type', 'App / Event', 'Duration (s)', 'Started At'],
                function ($writer) use ($query, $timezone) {
                    $query->chunk(500, function ($records) use ($writer, $timezone) {
                        foreach ($records as $item) {
                            $writer([
                                $item->device?->employee?->name ?? 'Unassigned',
                                $item->windows_username,
                                $item->device?->name,
                                $item->device?->device_uid,
                                $item->type,
                                $item->app_name ?? $item->type,
                                $item->duration_seconds ?? 0,
                                $item->started_at?->copy()->timezone($timezone)->toIso8601String(),
                            ]);
                        }
                    });
                }
            );
        }

        $records = $query->paginate(20)->withQueryString();

        return view('admin.reports.employee-activity', compact('records', 'employees'));
    }

    /**
     * Report 11: Screen Time Report (with date filter and CSV export).
     */
    public function screenTime(Request $request): View|StreamedResponse
    {
        $devices = Device::orderBy('name')->get();
        $employees = Employee::orderBy('name')->get();

        $query = DeviceActivity::query()
            ->join('devices', 'device_activities.device_id', '=', 'devices.id')
            ->leftJoin('employees', 'devices.employee_id', '=', 'employees.id')
            ->where('device_activities.type', 'app_focus')
            ->whereNotIn(DB::raw('COALESCE(device_activities.process_name, "")'), config('monitoring.ignored_system_processes', []))
            ->when($request->filled('device_id'), fn ($q) => $q->where('devices.id', $request->device_id))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('devices.employee_id', $request->employee_id))
            ->when($request->filled('from'), fn ($q) => $q->where('device_activities.started_at', '>=', DashboardTime::dateBoundary($request->from)))
            ->when($request->filled('to'), fn ($q) => $q->where('device_activities.started_at', '<', DashboardTime::dateBoundary($request->to, nextDay: true)))
            ->groupBy('devices.id', 'devices.name', 'devices.device_uid', 'devices.platform', 'employees.name')
            ->select([
                'devices.id as device_id',
                'devices.name as device_name',
                'devices.device_uid',
                'devices.platform',
                'employees.name as employee_name',
                DB::raw('SUM(COALESCE(device_activities.duration_seconds, 0)) as total_seconds'),
                DB::raw('COUNT(*) as event_count'),
            ])
            ->orderByDesc('total_seconds');

        if ($request->input('export') === 'csv') {
            $rows = $query->get();

            return CsvExportService::stream(
                'screen_time_report_' . now()->format('Ymd_His') . '.csv',
                ['Device', 'Device UID', 'Platform', 'Employee', 'Mode', 'Total Seconds', 'Events'],
                function ($writer) use ($rows) {
                    foreach ($rows as $row) {
                        $writer([
                            $row->device_name,
                            $row->device_uid,
                            $row->platform,
                            $row->employee_name ?? 'Unassigned',
                            $row->platform === 'android' ? 'Screen-on time (no true idle)' : 'Active foreground time',
                            (int) $row->total_seconds,
                            (int) $row->event_count,
                        ]);
                    }
                }
            );
        }

        $records = $query->paginate(20)->withQueryString();

        return view('admin.reports.screen-time', compact('records', 'devices', 'employees'));
    }

    /**
     * Report 12: Android Enterprise Compliance Report (with organization isolation and CSV export).
     */
    public function androidCompliance(Request $request, AndroidPolicySync $sync): View|StreamedResponse
    {
        $user = $request->user();
        $organizations = $user?->isSuperAdmin()
            ? DB::table('android_management_organizations as org')
                ->join('android_management_memberships as m', 'm.organization_id', '=', 'org.id')
                ->where('m.user_id', $user->id)
                ->orderBy('org.name')
                ->get(['org.id', 'org.name'])
            : collect();

        $orgIds = $organizations->pluck('id')->all();
        $selectedOrg = $request->input('organization_id');
        if ($selectedOrg && ! in_array($selectedOrg, $orgIds, true)) {
            abort(404);
        }

        $orgNames = $organizations->pluck('name', 'id');

        $query = AndroidManagementEnrollment::with('device')
            ->when(empty($orgIds), fn ($q) => $q->whereRaw('1 = 0'))
            ->when(! empty($orgIds), fn ($q) => $q->whereIn('organization_id', $selectedOrg ? [$selectedOrg] : $orgIds))
            ->orderBy('device_id');

        $rows = $query->lazyById(200, 'device_id')->chunk(200)->flatMap(function ($batch) use ($sync, $orgNames) {
            $enrollments = $batch->collect();
            $snapshots = $sync->complianceBatch($enrollments)->keyBy('device_id');

            return $enrollments->map(function (AndroidManagementEnrollment $enrollment) use ($snapshots, $orgNames) {
                $compliance = $snapshots->get($enrollment->device_id);
                $observed = $compliance['last_result']['observed'] ?? [];
                $errors = $compliance['last_result']['errors'] ?? [];

                return (object) [
                    'organization_name' => $orgNames->get($enrollment->organization_id, $enrollment->organization_id),
                    'device_name' => $enrollment->device?->name ?? 'Unknown',
                    'device_uid' => $compliance['device_uid'],
                    'desired_policy_id' => $compliance['desired_policy_id'],
                    'desired_version' => $compliance['desired_version'],
                    'status' => $compliance['status'],
                    'kiosk_mode' => $compliance['kiosk_enforcement']['mode'] ?? 'Unknown',
                    'kiosk_desired_mode' => $compliance['kiosk_enforcement']['desired_mode'],
                    'kiosk_enforcement' => $compliance['kiosk_enforcement']['status'],
                    'kiosk_apps' => $compliance['kiosk_enforcement']['applications'],
                    'management_sync_at' => $compliance['last_seen'],
                    'runtime_permissions_applied' => $observed['runtime_permissions_applied'] ?? null,
                    'application_rules_applied' => $observed['application_rules_applied'] ?? null,
                    'usb_data_signaling' => $compliance['capabilities']['usb_data_signaling'] ?? null,
                    'usb_data_unsupported' => $compliance['usb_data_unsupported'] ?? false,
                    'errors' => is_array($errors) ? implode('; ', $errors) : '',
                    'last_result_at' => $compliance['last_result_at'],
                ];
            });
        })->when($request->filled('status'), fn ($c) => $c->where('status', $request->status))->values();

        if ($request->input('export') === 'csv') {
            return CsvExportService::stream(
                'android_compliance_report_' . now()->format('Ymd_His') . '.csv',
                ['Organization', 'Device', 'Device UID', 'Policy ID', 'Version', 'Status', 'Kiosk Mode', 'Permissions Applied', 'App Rules Applied', 'Errors', 'Last Reported At', 'Desired Kiosk Mode', 'Kiosk Enforcement', 'Kiosk Applications', 'Last Management Sync'],
                function ($writer) use ($rows) {
                    foreach ($rows as $row) {
                        $writer([
                            $row->organization_name,
                            $row->device_name,
                            $row->device_uid,
                            $row->desired_policy_id,
                            $row->desired_version,
                            $row->status,
                            $row->kiosk_mode,
                            $row->runtime_permissions_applied === null ? '' : ($row->runtime_permissions_applied ? 'Yes' : 'No'),
                            $row->application_rules_applied === null ? '' : ($row->application_rules_applied ? 'Yes' : 'No'),
                            $row->errors,
                            $row->last_result_at?->toIso8601String() ?? '',
                            $row->kiosk_desired_mode,
                            $row->kiosk_enforcement,
                            implode('; ', array_map(fn ($app) => implode(' / ', $app), $row->kiosk_apps)),
                            $row->management_sync_at?->toIso8601String() ?? '',
                        ]);
                    }
                }
            );
        }

        $page = \Illuminate\Pagination\Paginator::resolveCurrentPage();
        $perPage = 25;
        $records = new \Illuminate\Pagination\Paginator(
            $rows->skip(($page - 1) * $perPage)->take($perPage + 1)->collect(),
            $perPage,
            $page,
            ['path' => $request->url()],
        );

        return view('admin.reports.android-compliance', [
            'rows' => $records->withQueryString(),
            'organizations' => $organizations,
        ]);
    }

    /**
     * Report 13: Android Kiosk & Policy Audit Report (with organization isolation and CSV export).
     */
    public function androidKioskAudit(Request $request): View|StreamedResponse
    {
        $user = $request->user();
        $organizations = $user?->isSuperAdmin()
            ? DB::table('android_management_organizations as org')
                ->join('android_management_memberships as m', 'm.organization_id', '=', 'org.id')
                ->where('m.user_id', $user->id)
                ->orderBy('org.name')
                ->get(['org.id', 'org.name'])
            : collect();

        $orgIds = $organizations->pluck('id')->all();
        $selectedOrg = $request->input('organization_id');
        if ($selectedOrg && ! in_array($selectedOrg, $orgIds, true)) {
            abort(404);
        }

        $targetOrgs = $selectedOrg ? [$selectedOrg] : $orgIds;

        $query = AuditLog::with('user')
            ->where('action', 'like', 'android_policy.%')
            ->when(empty($targetOrgs), fn ($q) => $q->whereRaw('1 = 0'))
            ->when(! empty($targetOrgs), function ($q) use ($targetOrgs) {
                $q->where(function ($inner) use ($targetOrgs) {
                    foreach ($targetOrgs as $orgId) {
                        $inner->orWhere('meta->organization_id', $orgId);
                    }
                });
            })
            ->when($request->filled('action'), fn ($q) => $q->where('action', $request->action))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', DashboardTime::dateBoundary($request->from)))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<', DashboardTime::dateBoundary($request->to, nextDay: true)))
            ->latest('id');

        if ($request->input('export') === 'csv') {
            return CsvExportService::stream(
                'android_kiosk_audit_report_' . now()->format('Ymd_His') . '.csv',
                ['ID', 'Action', 'Actor', 'Target Type', 'Target ID', 'Metadata', 'Timestamp'],
                function ($writer) use ($query) {
                    $query->chunk(500, function ($records) use ($writer) {
                        foreach ($records as $log) {
                            $writer([
                                $log->id,
                                $log->action,
                                $log->user?->name ?? 'System',
                                $log->target_type,
                                $log->target_id,
                                json_encode($log->meta ?? []),
                                $log->created_at?->toIso8601String(),
                            ]);
                        }
                    });
                }
            );
        }

        $records = $query->paginate(25)->withQueryString();

        return view('admin.reports.android-kiosk-audit', compact('records', 'organizations'));
    }
}
