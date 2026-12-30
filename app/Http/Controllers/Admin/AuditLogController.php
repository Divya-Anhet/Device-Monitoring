<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\DashboardTime;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\EmmDevice;
use App\Models\PolicyAssignment;
use App\Models\PolicyProfile;
use App\Models\RemoteSession;
use App\Models\RemoteSupportSession;
use App\Models\Scopes\OrganizationDeviceScope;
use App\Models\ScreenSession;
use App\Models\User;
use App\Services\CsvExportService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditLogController extends Controller
{
    /**
     * Display audit log history.
     */
    public function index(Request $request): View|StreamedResponse
    {
        $users = User::orderBy('name')->get();
        $actionLabels = AuditLog::ACTION_LABELS;

        $hidden = OrganizationDeviceScope::hiddenDeviceIds($request->user()->id);
        $hiddenUids = Device::withoutGlobalScope(OrganizationDeviceScope::class)
            ->whereIn('id', clone $hidden)->select('device_uid');
        $organizations = \Illuminate\Support\Facades\DB::table('android_management_memberships')
            ->where('user_id', $request->user()->id)->select('organization_id');
        $query = AuditLog::with('user')
            ->where(fn ($filter) => $filter->where('action', 'not like', 'android_policy.%')
                ->where('action', 'not like', 'android_app.%')
                ->orWhereIn('meta->organization_id', $organizations))
            ->where(fn ($query) => $query->whereNull('meta->conflicting_device_uid')
                ->orWhereNotIn('meta->conflicting_device_uid', $hiddenUids))
            ->where(fn ($query) => $query->whereNull('meta->device_id')->orWhereNotIn('meta->device_id', clone $hidden))
            ->where(fn ($filter) => $filter->whereNull('target_type')->orWhereNot(fn ($query) => $query->where('target_type', Device::class)->whereIn('target_id', clone $hidden)));
        foreach ([DeviceCommand::class, ScreenSession::class, RemoteSession::class, RemoteSupportSession::class, EmmDevice::class] as $target) {
            $hiddenTargets = $target::withoutGlobalScope(OrganizationDeviceScope::class)
                ->whereIn('device_id', clone $hidden)->select('id');
            $query->where(fn ($filter) => $filter->whereNull('target_type')->orWhereNot(fn ($match) => $match->where('target_type', $target)->whereIn('target_id', $hiddenTargets)));
        }
        $hiddenPolicyProfiles = PolicyAssignment::forHiddenDevices($request->user()->id)->select('policy_profile_id');
        $query->where(fn ($filter) => $filter->whereNull('target_type')->orWhereNot(fn ($match) => $match->where('target_type', PolicyProfile::class)
            ->whereIn('target_id', $hiddenPolicyProfiles)));

        $query
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->user_id))
            ->when($request->filled('action'), fn ($q) => $q->where('action', $request->action))
            ->when($request->filled('start_date'), fn ($q) => $q->where('created_at', '>=', DashboardTime::dateBoundary($request->start_date)))
            ->when($request->filled('end_date'), fn ($q) => $q->where('created_at', '<', DashboardTime::dateBoundary($request->end_date, nextDay: true)))
            ->latest('created_at')
            ->latest('id');

        if ($request->input('export') === 'csv') {
            return CsvExportService::stream(
                'audit_logs_' . now()->format('Ymd_His') . '.csv',
                ['ID', 'User', 'Action', 'Target', 'IP Address', 'Details', 'Timestamp'],
                function ($writer) use ($query) {
                    $query->chunk(500, function ($records) use ($writer) {
                        AuditLog::preloadTargets($records);
                        foreach ($records as $log) {
                            $details = collect($log->formatted_meta)
                                ->map(fn (array $item) => "{$item['label']}: {$item['value']}")
                                ->implode(' | ');

                            $writer([
                                $log->id,
                                $log->user?->name ?? 'System/Guest',
                                $log->action_label,
                                $log->target_label ?? '—',
                                $log->ip_address,
                                $details !== '' ? $details : '—',
                                $log->created_at?->toIso8601String(),
                            ]);
                        }
                    });
                }
            );
        }

        $records = $query->paginate(20)->withQueryString();
        AuditLog::preloadTargets($records->getCollection());

        return view('admin.audit-logs.index', compact('records', 'users', 'actionLabels'));
    }
}
