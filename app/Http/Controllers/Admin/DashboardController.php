<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Employee;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /**
     * Display the super admin dashboard.
     */
    public function index(): View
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

        return view('admin.dashboard', compact('stats', 'recentActivities'));
    }
}
