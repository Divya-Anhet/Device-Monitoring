<x-layouts.admin>
    <x-slot:title>Android Enterprise Compliance</x-slot:title>

    <div class="space-y-6">
        <div class="sm:flex sm:items-center sm:justify-between">
            <h1 class="text-2xl font-bold tracking-tight text-slate-900">Android Enterprise Compliance</h1>
            <a href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 shadow-xs ring-1 ring-inset ring-slate-300 hover:bg-slate-50">
                Export CSV
            </a>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
            <form method="GET" action="{{ route('admin.reports.android-compliance') }}" class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div>
                    <label class="block text-xs font-medium text-slate-700">Organization</label>
                    <select name="organization_id" class="mt-1 block w-full rounded-lg border-slate-300 py-1.5 text-sm">
                        <option value="">All Authorized Organizations</option>
                        @foreach($organizations as $org)
                            <option value="{{ $org->id }}" {{ request('organization_id') === $org->id ? 'selected' : '' }}>{{ $org->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700">Status</label>
                    <select name="status" class="mt-1 block w-full rounded-lg border-slate-300 py-1.5 text-sm">
                        <option value="">All</option>
                        @foreach(['compliant', 'noncompliant', 'waiting_for_unlock', 'pending', 'dispatched', 'unsupported', 'offline', 'stale_enforcement', 'agent_update_required', 'kiosk_exited', 'kiosk_deactivation_pending', 'unassigned'] as $st)
                            <option value="{{ $st }}" {{ request('status') === $st ? 'selected' : '' }}>{{ $st }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex items-end gap-2">
                    <button type="submit" class="w-full rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white hover:bg-indigo-500">Filter</button>
                    <a href="{{ route('admin.reports.android-compliance') }}" class="rounded-lg bg-slate-100 px-3 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-200">Reset</a>
                </div>
            </form>
        </div>

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                    <thead class="bg-slate-50 text-xs font-medium uppercase tracking-wider text-slate-500">
                        <tr>
                            <th class="px-6 py-3">Organization</th>
                            <th class="px-6 py-3">Device</th>
                            <th class="px-6 py-3">Policy / Ver</th>
                            <th class="px-6 py-3">Status</th>
                            <th class="px-6 py-3">Kiosk</th>
                            <th class="px-6 py-3">Permissions</th>
                            <th class="px-6 py-3">Errors</th>
                            <th class="px-6 py-3">Last Reported</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 text-slate-700">
                        @forelse($rows as $row)
                            <tr>
                                <td class="px-6 py-4 text-xs">{{ $row->organization_name }}</td>
                                <td class="px-6 py-4">
                                    <div class="font-medium text-slate-900">{{ $row->device_name }}</div>
                                    <div class="text-xs text-slate-500">{{ $row->device_uid }}</div>
                                    @if ($row->usb_data_signaling === false)
                                        <div class="mt-1 text-xs font-medium text-amber-800">USB data restriction: Unsupported by hardware</div>
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-xs">#{{ $row->desired_policy_id ?? '-' }} v{{ $row->desired_version ?? '-' }}</td>
                                <td class="px-6 py-4 text-xs font-semibold">{{ $row->status }}</td>
                                <td class="px-6 py-4 text-xs">
                                    <div>Desired {{ $row->kiosk_desired_mode }} · Observed {{ $row->kiosk_mode }}</div>
                                    <div>{{ str_replace('_', ' ', $row->kiosk_enforcement) }}</div>
                                    @foreach ($row->kiosk_apps as $app)
                                        <div>{{ $app['package'] }} · {{ $app['source'] === 'installed' ? 'Installed inventory' : 'Approved APK catalog' }} · {{ str_replace('_', ' ', $app['availability']) }}</div>
                                    @endforeach
                                    @if ($row->management_sync_at)
                                        <div class="text-slate-500">Management sync {{ \App\Support\DashboardTime::format($row->management_sync_at) }}</div>
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-xs">{{ $row->runtime_permissions_applied === null ? '—' : ($row->runtime_permissions_applied ? 'Applied' : 'Failed') }}</td>
                                <td class="px-6 py-4 text-xs text-rose-600">{{ $row->errors ?: '—' }}</td>
                                <td class="px-6 py-4 text-xs">{{ \App\Support\DashboardTime::format($row->last_result_at) ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="px-6 py-8 text-center text-sm text-slate-500">No Android compliance records found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        {{ $rows->links() }}
    </div>
</x-layouts.admin>
