<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Employee;
use App\Models\SecurityAlert;
use App\Models\Zone;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /**
     * Display the super admin dashboard.
     */
    public function index(Request $request): View
    {
        $offlineSeconds = (int) config('monitoring.offline_after_seconds', 60);

        $stats = [
            'total_devices' => Device::count(),
            'enrolled_devices' => Device::where('status', 'enrolled')->count(),
            'online_devices' => Device::where('status', 'enrolled')->where('last_seen_at', '>=', now()->subSeconds($offlineSeconds))->count(),
            'offline_devices' => Device::where('status', 'enrolled')->where(function ($q) use ($offlineSeconds) {
                $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', now()->subSeconds($offlineSeconds));
            })->count(),
            'locked_devices' => Device::where('status', 'enrolled')->where(function ($q) {
                $q->where('admin_locked', true)->orWhere('locked_state', true);
            })->count(),
            'unlocked_devices' => Device::where('status', 'enrolled')
                ->where('admin_locked', false)
                ->where('locked_state', false)
                ->count(),
            'admin_locked_devices' => Device::where('status', 'enrolled')->where('admin_locked', true)->count(),
            'total_employees' => Employee::count(),
        ];

        $recentDevices = Device::with('employee')
            ->whereNotNull('last_seen_at')
            ->latest('last_seen_at')
            ->take(5)
            ->get();

        $recentActivities = $recentDevices->map(function (Device $device) {
            return [
                'description' => "Device [{$device->name}] ({$device->device_uid}) assigned to {$device->employee?->name} reported telemetry.",
                'time' => $device->last_seen_at?->diffForHumans() ?? 'Just now',
            ];
        })->all();

        // Zone / location / status filters for the device list. Unknown values are ignored.
        $zones = config('zones', []);
        foreach (Zone::with('locations')->orderBy('name')->get() as $masterZone) {
            $zones[$masterZone->name] = array_values(array_unique([
                ...($zones[$masterZone->name] ?? []),
                ...$masterZone->locations->pluck('name')->all(),
            ]));
        }

        $zoneParam = (string) $request->query('zone', '');
        $zone = array_key_exists($zoneParam, $zones) ? $zoneParam : null;

        $locationParam = (string) $request->query('location', '');
        $location = $zone !== null && in_array($locationParam, $zones[$zone], true) ? $locationParam : null;

        $statusParam = (string) $request->query('status', '');
        $status = in_array($statusParam, ['online', 'offline', 'locked'], true) ? $statusParam : null;

        $threshold = now()->subSeconds($offlineSeconds);

        $devices = Device::with(['employee', 'assignedZone', 'assignedLocation'])
            ->where('status', 'enrolled')
            ->when($zone !== null, fn ($q) => $q->where(fn ($placement) => $placement
                ->where(fn ($legacy) => $legacy->whereNull('zone_id')->where('zone', $zone))
                ->orWhereRelation('assignedZone', 'name', '=', $zone)))
            ->when($location !== null, fn ($q) => $q->where(fn ($placement) => $placement
                ->where(fn ($legacy) => $legacy->whereNull('location_id')->where('location', $location))
                ->orWhereRelation('assignedLocation', 'name', '=', $location)))
            ->when($status === 'online', fn ($q) => $q->where('last_seen_at', '>=', $threshold))
            ->when($status === 'offline', fn ($q) => $q->where(function ($inner) use ($threshold) {
                $inner->whereNull('last_seen_at')->orWhere('last_seen_at', '<', $threshold);
            }))
            ->when($status === 'locked', fn ($q) => $q->where(function ($inner) {
                $inner->where('admin_locked', true)->orWhere('locked_state', true);
            }))
            ->orderByDesc('last_seen_at')
            ->paginate(10)
            ->withQueryString();

        $filters = ['zone' => $zone, 'location' => $location, 'status' => $status];

        $uninstallAlerts = Device::with('employee')
            ->whereNotNull('uninstalled_at')
            ->whereNull('uninstall_acknowledged_at')
            ->latest('uninstalled_at')
            ->get();

        $securityAlerts = SecurityAlert::with('device.employee')
            ->whereNull('acknowledged_at')
            ->latest('detected_at')
            ->take(10)
            ->get();

        return view('admin.dashboard', compact('stats', 'recentActivities', 'devices', 'zones', 'filters', 'uninstallAlerts', 'securityAlerts'));
    }
}
