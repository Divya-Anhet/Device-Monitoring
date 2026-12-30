<x-layouts.admin>
    <x-slot:title>Tamper &amp; Security Alerts</x-slot:title>

    <div class="space-y-6">
        <div class="sm:flex sm:items-center sm:justify-between">
            <h1 class="text-2xl font-bold tracking-tight text-slate-900">Tamper &amp; Security Alerts</h1>
            <a href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 shadow-xs ring-1 ring-inset ring-slate-300 hover:bg-slate-50">
                Export CSV
            </a>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
            <form method="GET" action="{{ route('admin.reports.tamper-alerts') }}" class="grid grid-cols-1 gap-4 sm:grid-cols-4">
                <div>
                    <label class="block text-xs font-medium text-slate-700">Device</label>
                    <select name="device_id" class="mt-1 block w-full rounded-lg border-slate-300 py-1.5 text-sm">
                        <option value="">All Devices</option>
                        @foreach($devices as $dev)
                            <option value="{{ $dev->id }}" {{ request('device_id') == $dev->id ? 'selected' : '' }}>{{ $dev->name }} ({{ $dev->device_uid }})</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700">Alert Type</label>
                    <select name="alert_type" class="mt-1 block w-full rounded-lg border-slate-300 py-1.5 text-sm">
                        <option value="">All Types</option>
                        @foreach(\App\Models\SecurityAlert::TYPE_LABELS as $key => $label)
                            <option value="{{ $key }}" {{ request('alert_type') == $key ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700">State</label>
                    <select name="state" class="mt-1 block w-full rounded-lg border-slate-300 py-1.5 text-sm">
                        <option value="">All</option>
                        <option value="open" {{ request('state') === 'open' ? 'selected' : '' }}>Open</option>
                        <option value="acknowledged" {{ request('state') === 'acknowledged' ? 'selected' : '' }}>Acknowledged</option>
                        <option value="resolved" {{ request('state') === 'resolved' ? 'selected' : '' }}>Resolved</option>
                    </select>
                </div>
                <div class="flex items-end gap-2">
                    <button type="submit" class="w-full rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white hover:bg-indigo-500">Filter</button>
                    <a href="{{ route('admin.reports.tamper-alerts') }}" class="rounded-lg bg-slate-100 px-3 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-200">Reset</a>
                </div>
            </form>
        </div>

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                    <thead class="bg-slate-50 text-xs font-medium uppercase tracking-wider text-slate-500">
                        <tr>
                            <th class="px-6 py-3">Device</th>
                            <th class="px-6 py-3">Alert Type</th>
                            <th class="px-6 py-3">Message</th>
                            <th class="px-6 py-3">Detected At</th>
                            <th class="px-6 py-3">Status</th>
                            <th class="px-6 py-3 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 text-slate-700">
                        @forelse($records as $rec)
                            <tr>
                                <td class="px-6 py-4">
                                    <div class="font-medium text-slate-900">{{ $rec->device?->name }}</div>
                                    <div class="text-xs text-slate-500">{{ $rec->device?->device_uid }}</div>
                                </td>
                                <td class="px-6 py-4 text-xs font-semibold">{{ \App\Models\SecurityAlert::TYPE_LABELS[$rec->alert_type] ?? $rec->alert_type }}</td>
                                <td class="px-6 py-4 text-xs">{{ $rec->message }}</td>
                                <td class="px-6 py-4 text-xs">{{ \App\Support\DashboardTime::format($rec->detected_at) }}</td>
                                <td class="px-6 py-4">
                                    @if ($rec->resolved_at)
                                        <span class="rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-800">Resolved</span>
                                    @elseif ($rec->acknowledged_at)
                                        <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-700">Acknowledged</span>
                                    @else
                                        <span class="rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-800 ring-1 ring-amber-600/20">Open</span>
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-right">
                                    @if (! $rec->acknowledged_at && ! $rec->resolved_at)
                                        <form method="POST" action="{{ route('admin.security-alerts.acknowledge', $rec) }}">
                                            @csrf
                                            <button type="submit" class="rounded-md bg-amber-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-amber-700">Acknowledge</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-6 py-10 text-center text-sm text-slate-500">No tamper or security alerts recorded.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($records->hasPages())
                <div class="border-t border-slate-200 bg-white px-6 py-4">{{ $records->links() }}</div>
            @endif
        </div>
    </div>
</x-layouts.admin>
