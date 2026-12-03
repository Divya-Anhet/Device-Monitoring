<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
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

        $query = AuditLog::with('user')
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->user_id))
            ->when($request->filled('action'), fn ($q) => $q->where('action', $request->action))
            ->when($request->filled('start_date'), fn ($q) => $q->where('created_at', '>=', Carbon::parse($request->start_date)->startOfDay()))
            ->when($request->filled('end_date'), fn ($q) => $q->where('created_at', '<=', Carbon::parse($request->end_date)->endOfDay()))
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
