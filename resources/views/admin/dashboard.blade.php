<x-layouts.admin :title="'Admin Dashboard - ' . config('app.name')" headerTitle="Dashboard">
    <div class="space-y-6">
        <!-- Welcome Hero Banner -->
        <div class="relative overflow-hidden rounded-2xl bg-gradient-to-r from-slate-900 via-indigo-950 to-slate-900 p-6 sm:p-8 text-white shadow-md border border-slate-800">
            <div class="relative z-10 max-w-2xl">
                <h1 class="text-2xl sm:text-3xl font-bold tracking-tight text-white">
                    Welcome back, {{ auth()->user()->name }}
                </h1>
            </div>
            <!-- Background decorative glow -->
            <div class="absolute -right-10 -bottom-10 h-64 w-64 rounded-full bg-indigo-500/10 blur-3xl pointer-events-none"></div>
        </div>

        @if (!empty($securityAlerts) && $securityAlerts->isNotEmpty())
            <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 shadow-xs">
                <div class="flex items-start gap-3">
                    <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-amber-100 text-amber-700">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.75h.008v.008H12v-.008zM10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
                        </svg>
                    </div>
                    <div class="flex-1 space-y-2">
                        <h3 class="text-sm font-semibold text-amber-900">Tamper &amp; Security Alerts ({{ $securityAlerts->count() }})</h3>
                        <ul class="space-y-2">
                            @foreach ($securityAlerts as $secAlert)
                                <li class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between rounded-lg bg-white/80 px-3 py-2 border border-amber-200/70 text-xs">
                                    <div class="text-amber-900">
                                        <span class="font-semibold">{{ \App\Models\SecurityAlert::TYPE_LABELS[$secAlert->alert_type] ?? $secAlert->alert_type }}</span>
                                        — {{ $secAlert->message }}
                                        <span class="text-amber-700">({{ $secAlert->detected_at?->diffForHumans() }})</span>
                                    </div>
                                    <form method="POST" action="{{ route('admin.security-alerts.acknowledge', $secAlert) }}" class="shrink-0">
                                        @csrf
                                        <button type="submit" class="rounded-md bg-amber-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-amber-700">Acknowledge</button>
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            </div>
        @endif

        @if (!empty($uninstallAlerts) && $uninstallAlerts->isNotEmpty())
            <div class="rounded-xl border border-rose-200 bg-rose-50 p-4 shadow-xs">
                <div class="flex items-start gap-3">
                    <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-rose-100 text-rose-600">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z" />
                        </svg>
                    </div>
                    <div class="flex-1 space-y-2">
                        <h3 class="text-sm font-semibold text-rose-900">Agent Uninstall Alert ({{ $uninstallAlerts->count() }})</h3>
                        <ul class="space-y-2">
                            @foreach ($uninstallAlerts as $alertDevice)
                                <li class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between rounded-lg bg-white/80 px-3 py-2 border border-rose-200/70 text-xs">
                                    <div class="text-rose-900">
                                        <a href="{{ route('admin.devices.show', $alertDevice) }}" class="font-semibold hover:underline">
                                            {{ $alertDevice->name }} ({{ $alertDevice->device_uid }})
                                        </a>
                                        — assigned to <span class="font-medium">{{ $alertDevice->employee?->name ?? 'Unassigned' }}</span>
                                        @if ($alertDevice->platform === 'android')
                                            ended Android monitoring and started removal {{ $alertDevice->uninstalled_at?->diffForHumans() }}.
                                        @else
                                            uninstalled the monitoring agent {{ $alertDevice->uninstalled_at?->diffForHumans() }}.
                                        @endif
                                    </div>
                                    <form method="POST" action="{{ route('admin.devices.acknowledge-uninstall', $alertDevice) }}" class="shrink-0">
                                        @csrf
                                        <button type="submit" class="rounded-md border border-rose-200 bg-white px-2.5 py-1 font-medium text-rose-700 hover:bg-rose-100 transition">
                                            Dismiss
                                        </button>
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            </div>
        @endif

        <!-- Metric Summary Cards -->
        <div>
            <h2 class="text-sm font-semibold uppercase tracking-wider text-slate-500 mb-4">Device & Workforce Metrics</h2>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                <!-- Total Registered Devices -->
                <div class="relative overflow-hidden rounded-xl bg-white p-5 shadow-xs border border-slate-200">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-medium text-slate-500 uppercase tracking-wider">Total Registered Devices</p>
                            <p class="mt-2 text-3xl font-bold tracking-tight text-slate-900">
                                {{ number_format($stats['total_devices'] ?? 0) }}
                            </p>
                        </div>
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-slate-100 text-slate-700">
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 01-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0115 18.257V17.25m6-12V15a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 15V5.25m18 0A2.25 2.25 0 0018.75 3H5.25A2.25 2.25 0 003 5.25m18 0H3" />
                            </svg>
                        </div>
                    </div>
                    <div class="mt-4 flex items-center gap-1.5 text-xs text-slate-500">
                        <span class="inline-flex items-center rounded-md bg-slate-100 px-1.5 py-0.5 font-medium text-slate-600">{{ number_format($stats['enrolled_devices'] ?? 0) }} enrolled</span>
                        <span>across all departments</span>
                    </div>
                </div>

                <!-- Online Devices -->
                <div class="relative overflow-hidden rounded-xl bg-white p-5 shadow-xs border border-slate-200">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-medium text-slate-500 uppercase tracking-wider">Online Devices</p>
                            <p class="mt-2 text-3xl font-bold tracking-tight text-emerald-600">
                                {{ number_format($stats['online_devices'] ?? 0) }}
                            </p>
                        </div>
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600">
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9.348 14.652a3.75 3.75 0 010-5.304m5.304 0a3.75 3.75 0 010 5.304m-7.425 2.121a6.75 6.75 0 010-9.546m9.546 0a6.75 6.75 0 010 9.546M5.106 18.894c-3.808-3.807-3.808-9.98 0-13.788m13.788 0c3.808 3.807 3.808 9.98 0 13.788M12 12h.008v.008H12V12z" />
                            </svg>
                        </div>
                    </div>
                    <div class="mt-4 flex items-center gap-1.5 text-xs text-emerald-600">
                        <span class="h-2 w-2 rounded-full bg-emerald-500"></span>
                        <span class="font-medium">Active heartbeat telemetry</span>
                    </div>
                </div>

                <!-- Offline Devices -->
                <div class="relative overflow-hidden rounded-xl bg-white p-5 shadow-xs border border-slate-200">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-medium text-slate-500 uppercase tracking-wider">Offline Devices</p>
                            <p class="mt-2 text-3xl font-bold tracking-tight text-slate-600">
                                {{ number_format($stats['offline_devices'] ?? 0) }}
                            </p>
                        </div>
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-slate-100 text-slate-500">
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 3l18 18M10.5 10.5a2.25 2.25 0 003 3m1.8-6.1A8.96 8.96 0 0012 6c-3.13 0-5.87 1.6-7.44 4a8.965 8.965 0 00-.76 6.8m13.4 1.4A8.965 8.965 0 0019.5 14" />
                            </svg>
                        </div>
                    </div>
                    <div class="mt-4 flex items-center gap-1.5 text-xs text-slate-500">
                        <span class="h-2 w-2 rounded-full {{ ($stats['offline_devices'] ?? 0) > 0 ? 'bg-amber-400' : 'bg-slate-400' }}"></span>
                        <span>{{ ($stats['offline_devices'] ?? 0) > 0 ? 'Currently disconnected' : 'No disconnected devices' }}</span>
                    </div>
                </div>

                <!-- Locked / Unlocked Devices -->
                <div class="relative overflow-hidden rounded-xl bg-white p-5 shadow-xs border border-slate-200">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-medium text-slate-500 uppercase tracking-wider">Locked Devices</p>
                            <div class="mt-2 flex items-baseline gap-2">
                                <span class="text-2xl font-bold tracking-tight text-amber-600">{{ number_format($stats['locked_devices'] ?? 0) }}</span>
                                <span class="text-xs font-medium text-slate-500">locked</span>
                                <span class="text-slate-300">/</span>
                                <span class="text-2xl font-bold tracking-tight text-slate-900">{{ number_format($stats['unlocked_devices'] ?? 0) }}</span>
                                <span class="text-xs font-medium text-slate-500">unlocked</span>
                            </div>
                        </div>
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-amber-50 text-amber-600">
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z" />
                            </svg>
                        </div>
                    </div>
                    <div class="mt-4 flex items-center gap-1.5 text-xs text-slate-500">
                        <span class="inline-flex items-center rounded-md bg-rose-50 px-1.5 py-0.5 font-medium text-rose-700">{{ number_format($stats['admin_locked_devices'] ?? 0) }} admin-locked</span>
                    </div>
                </div>

                <!-- Total Employees -->
                <div class="relative overflow-hidden rounded-xl bg-white p-5 shadow-xs border border-slate-200">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-medium text-slate-500 uppercase tracking-wider">Total Employees</p>
                            <p class="mt-2 text-3xl font-bold tracking-tight text-indigo-600">
                                {{ number_format($stats['total_employees'] ?? 0) }}
                            </p>
                        </div>
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-indigo-50 text-indigo-600">
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 002.625.372 9.337 9.337 0 004.121-.952 4.125 4.125 0 00-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 018.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0111.964-3.07M12 6.375a3.375 3.375 0 11-6.75 0 3.375 3.375 0 016.75 0zm8.25 2.25a2.625 2.625 0 11-5.25 0 2.625 2.625 0 015.25 0z" />
                            </svg>
                        </div>
                    </div>
                    <div class="mt-4 flex items-center gap-1.5 text-xs text-indigo-600">
                        <span class="inline-flex items-center rounded-md bg-indigo-50 px-1.5 py-0.5 font-medium text-indigo-700">Directory ready</span>
                        <span>for device binding</span>
                    </div>
                </div>
            </div>
        </div>

        @include('admin.partials.dashboard-devices')

        <!-- Recent Device Activity Section -->
        <div class="rounded-xl bg-white shadow-xs border border-slate-200">
                <div class="flex items-center justify-between border-b border-slate-200 px-6 py-4">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Recent Device Activity</h3>
                    </div>
                    <span class="inline-flex items-center rounded-md bg-slate-100 px-2 py-1 text-xs font-medium text-slate-600">
                        Real-time feed
                    </span>
                </div>

                <div class="p-6">
                    @if (!empty($recentActivities))
                        <div class="flow-root">
                            <ul role="list" class="-mb-8">
                                @foreach ($recentActivities as $activity)
                                    <li>
                                        <div class="relative pb-8">
                                            <div class="relative flex space-x-3">
                                                <div>
                                                    <span class="h-8 w-8 rounded-full bg-slate-100 flex items-center justify-center">
                                                        <svg class="h-4 w-4 text-slate-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z" />
                                                        </svg>
                                                    </span>
                                                </div>
                                                <div class="flex min-w-0 flex-1 justify-between space-x-4 pt-1.5">
                                                    <div>
                                                        <p class="text-sm text-slate-600">{{ $activity['description'] }}</p>
                                                    </div>
                                                    <div class="whitespace-nowrap text-right text-xs text-slate-400">
                                                        <time>{{ $activity['time'] }}</time>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @else
                        <!-- Empty State for Recent Activity -->
                        <div class="flex flex-col items-center justify-center py-12 text-center">
                            <div class="flex h-14 w-14 items-center justify-center rounded-2xl bg-slate-100 text-slate-400 mb-4 ring-1 ring-slate-200">
                                <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </div>
                            <h4 class="text-sm font-semibold text-slate-900">No recent device activity</h4>
                            <p class="mt-1 max-w-sm text-xs text-slate-500">
                                Device heartbeats, online/offline state changes, and compliance events will be streamed here automatically once devices are enrolled.
                            </p>
                            <div class="mt-4">
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-600">
                                    <svg class="h-3 w-3 text-slate-400 animate-spin" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                    </svg>
                                    Listening for incoming heartbeats
                                </span>
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</x-layouts.admin>
