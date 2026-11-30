<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceActivity;
use App\Models\DeviceCommand;
use App\Models\DeviceStatusLog;
use App\Models\Employee;
use App\Services\CsvExportService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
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
            ->when($request->filled('start_date'), fn ($q) => $q->where('started_at', '>=', Carbon::parse($request->start_date)->startOfDay()))
            ->when($request->filled('end_date'), fn ($q) => $q->where('started_at', '<=', Carbon::parse($request->end_date)->endOfDay()))
            ->latest('started_at');

        if ($request->input('export') === 'csv') {
            return CsvExportService::stream(
                'login_logout_report_' . now()->format('Ymd_His') . '.csv',
                ['ID', 'Device Name', 'Device UID', 'Employee', 'Event Type', 'Windows User', 'Started At', 'Ended At', 'Duration (seconds)'],
                function ($writer) use ($query) {
                    $query->chunk(500, function ($records) use ($writer) {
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
                                $item->duration_seconds ?? 0,
                            ]);
                        }
                    });
                }
            );
        }

        $records = $query->paginate(20)->withQueryString();

        return view('admin.reports.login-logout', compact('records', 'devices', 'employees'));
    }

    /**
     * Report 2: Aggregated duration per app per device/employee from app_focus.
     */
    public function appUsage(Request $request): View|StreamedResponse
    {
        $devices = Device::orderBy('name')->get();
        $employees = Employee::orderBy('name')->get();

        $query = DeviceActivity::with(['device.employee'])
            ->select('device_id', 'app_name', 'process_name', DB::raw('SUM(duration_seconds) as total_duration_seconds'), DB::raw('COUNT(*) as focus_count'))
            ->where('type', 'app_focus')
            ->whereNotNull('app_name')
            ->when($request->filled('device_id'), fn ($q) => $q->where('device_id', $request->device_id))
            ->when($request->filled('employee_id'), function ($q) use ($request) {
                $q->whereHas('device', fn ($dq) => $dq->where('employee_id', $request->employee_id));
            })
            ->when($request->filled('start_date'), fn ($q) => $q->where('started_at', '>=', Carbon::parse($request->start_date)->startOfDay()))
            ->when($request->filled('end_date'), fn ($q) => $q->where('started_at', '<=', Carbon::parse($request->end_date)->endOfDay()))
            ->groupBy('device_id', 'app_name', 'process_name')
            ->orderByDesc('total_duration_seconds');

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
                                $item->device?->employee?->name ?? 'Unassigned',
                                $item->app_name,
                                $item->process_name,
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
            ->when($request->filled('start_date'), fn ($q) => $q->where('changed_at', '>=', Carbon::parse($request->start_date)->startOfDay()))
            ->when($request->filled('end_date'), fn ($q) => $q->where('changed_at', '<=', Carbon::parse($request->end_date)->endOfDay()))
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
            ->when($request->filled('start_date'), fn ($q) => $q->where('created_at', '>=', Carbon::parse($request->start_date)->startOfDay()))
            ->when($request->filled('end_date'), fn ($q) => $q->where('created_at', '<=', Carbon::parse($request->end_date)->endOfDay()))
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
                                strtoupper($item->type),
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
}
