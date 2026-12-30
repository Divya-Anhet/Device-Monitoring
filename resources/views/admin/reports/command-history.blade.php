<x-layouts.admin>
    <x-slot:title>Command History Report</x-slot:title>

    <div class="space-y-6">
        <!-- Header -->
        <div class="sm:flex sm:items-center sm:justify-between">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-slate-900">Device Command History</h1>
            </div>
            <div class="mt-4 sm:mt-0">
                <a href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 shadow-xs ring-1 ring-inset ring-slate-300 hover:bg-slate-50">
                    <svg class="h-4 w-4 text-slate-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                    </svg>
                    Export CSV
                </a>
            </div>
        </div>

        <!-- Filter Bar -->
        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
            <form method="GET" action="{{ route('admin.reports.command-history') }}" class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-6">
                <div>
                    <label class="block text-xs font-medium text-slate-700">Device</label>
                    <select name="device_id" class="mt-1 block w-full rounded-lg border-slate-300 py-1.5 text-sm text-slate-800 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">All Devices</option>
                        @foreach($devices as $dev)
                            <option value="{{ $dev->id }}" {{ request('device_id') == $dev->id ? 'selected' : '' }}>{{ $dev->name }} ({{ $dev->device_uid }})</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700">Employee</label>
                    <select name="employee_id" class="mt-1 block w-full rounded-lg border-slate-300 py-1.5 text-sm text-slate-800 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">All Employees</option>
                        @foreach($employees as $emp)
                            <option value="{{ $emp->id }}" {{ request('employee_id') == $emp->id ? 'selected' : '' }}>{{ $emp->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700">Status</label>
                    <select name="status" class="mt-1 block w-full rounded-lg border-slate-300 py-1.5 text-sm text-slate-800 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">All Statuses</option>
                        <option value="pending" {{ request('status') == 'pending' ? 'selected' : '' }}>Pending</option>
                        <option value="sent" {{ request('status') == 'sent' ? 'selected' : '' }}>Sent</option>
                        <option value="success" {{ request('status') == 'success' ? 'selected' : '' }}>Success</option>
                        <option value="failed" {{ request('status') == 'failed' ? 'selected' : '' }}>Failed</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700">Start Date</label>
                    <input type="date" name="start_date" value="{{ request('start_date') }}" class="mt-1 block w-full rounded-lg border-slate-300 py-1.5 text-sm text-slate-800 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700">End Date</label>
                    <input type="date" name="end_date" value="{{ request('end_date') }}" class="mt-1 block w-full rounded-lg border-slate-300 py-1.5 text-sm text-slate-800 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                </div>
                <div class="flex items-end gap-2">
                    <button type="submit" class="w-full rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white shadow-xs hover:bg-indigo-500">Filter</button>
                    <a href="{{ route('admin.reports.command-history') }}" class="rounded-lg bg-slate-100 px-3 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-200">Reset</a>
                </div>
            </form>
        </div>

        <!-- Table -->
        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                    <thead class="bg-slate-50 text-xs font-medium uppercase tracking-wider text-slate-500">
                        <tr>
                            <th class="px-6 py-3">Device / Employee</th>
                            <th class="px-6 py-3">Command</th>
                            <th class="px-6 py-3">Status</th>
                            <th class="px-6 py-3">Issued By</th>
                            <th class="px-6 py-3">Sent / Completed</th>
                            <th class="px-6 py-3">Result / Notes</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 text-slate-700">
                        @forelse($records as $rec)
                            <tr class="hover:bg-slate-50/50">
                                <td class="px-6 py-4">
                                    <div class="font-medium text-slate-900">{{ $rec->device?->name }}</div>
                                    <div class="text-xs text-slate-500">{{ $rec->device?->device_uid }} &bull; {{ $rec->device?->employee?->name ?? 'Unassigned' }}</div>
                                </td>
                                <td class="px-6 py-4">
                                    @php
                                        $typeStyles = [
                                            'lock' => 'bg-rose-50 text-rose-700 ring-rose-600/20',
                                            'unlock' => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
                                            'restart' => 'bg-amber-50 text-amber-700 ring-amber-600/20',
                                        ];
                                    @endphp
                                    <span class="inline-flex items-center rounded-md px-2 py-1 text-xs font-semibold ring-1 ring-inset {{ $typeStyles[$rec->type] ?? 'bg-slate-100 text-slate-800 ring-slate-600/20' }}">
                                        {{ $rec->type_label }}
                                    </span>
                                </td>
                                <td class="px-6 py-4">
                                    @php
                                        $badgeStyles = [
                                            'pending' => 'bg-amber-50 text-amber-700 ring-amber-600/20',
                                            'sent' => 'bg-blue-50 text-blue-700 ring-blue-600/20',
                                            'success' => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
                                            'failed' => 'bg-rose-50 text-rose-700 ring-rose-600/20',
                                        ];
                                    @endphp
                                    <span class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium ring-1 ring-inset {{ $badgeStyles[$rec->status] ?? 'bg-slate-50 text-slate-700 ring-slate-600/20' }}">
                                        {{ ucfirst($rec->status) }}
                                    </span>
                                </td>
                                <td class="px-6 py-4 text-xs text-slate-600">{{ $rec->issuer?->name ?? 'System' }}</td>
                                <td class="px-6 py-4 text-xs text-slate-500">
                                    <div>Created: {{ \App\Support\DashboardTime::format($rec->created_at) }}</div>
                                    @if($rec->completed_at)
                                        <div class="text-slate-400">Done: {{ \App\Support\DashboardTime::format($rec->completed_at) }}</div>
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-xs text-slate-600">{{ $rec->result_message ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-6 py-8 text-center text-sm text-slate-500">No command records found matching your criteria.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($records->hasPages())
                <div class="border-t border-slate-200 px-6 py-4">
                    {{ $records->links() }}
                </div>
            @endif
        </div>
    </div>
</x-layouts.admin>
