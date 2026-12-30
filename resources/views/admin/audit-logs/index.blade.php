<x-layouts.admin>
    <x-slot:title>System Audit Logs</x-slot:title>

    <div class="space-y-6">
        <!-- Header -->
        <div class="sm:flex sm:items-center sm:justify-between">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-slate-900">Audit Logs</h1>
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
            <form method="GET" action="{{ route('admin.audit-logs.index') }}" class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
                <div>
                    <label class="block text-xs font-medium text-slate-700">User</label>
                    <select name="user_id" class="mt-1 block w-full rounded-lg border-slate-300 py-1.5 text-sm text-slate-800 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">All Users</option>
                        @foreach($users as $u)
                            <option value="{{ $u->id }}" {{ request('user_id') == $u->id ? 'selected' : '' }}>{{ $u->name }} ({{ $u->email }})</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700">Action</label>
                    <select name="action" class="mt-1 block w-full rounded-lg border-slate-300 py-1.5 text-sm text-slate-800 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">All Actions</option>
                        @foreach($actionLabels as $code => $label)
                            <option value="{{ $code }}" {{ request('action') === $code ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                        @if(request('action') && ! array_key_exists(request('action'), $actionLabels))
                            <option value="{{ request('action') }}" selected>{{ \Illuminate\Support\Str::headline(request('action')) }}</option>
                        @endif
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
                    <a href="{{ route('admin.audit-logs.index') }}" class="rounded-lg bg-slate-100 px-3 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-200">Reset</a>
                </div>
            </form>
        </div>

        <!-- Table -->
        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                    <thead class="bg-slate-50 text-xs font-medium uppercase tracking-wider text-slate-500">
                        <tr>
                            <th class="px-6 py-3">Timestamp</th>
                            <th class="px-6 py-3">User</th>
                            <th class="px-6 py-3">Action</th>
                            <th class="px-6 py-3">Target</th>
                            <th class="px-6 py-3">IP Address</th>
                            <th class="px-6 py-3">Details</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 text-slate-700">
                        @forelse($records as $log)
                            <tr class="hover:bg-slate-50/50">
                                <td class="px-6 py-4 text-xs font-mono text-slate-500 whitespace-nowrap">{{ \App\Support\DashboardTime::format($log->created_at) }}</td>
                                <td class="px-6 py-4">
                                    <div class="font-medium text-slate-900">{{ $log->user?->name ?? 'System / Agent' }}</div>
                                    @if($log->user?->email)
                                        <div class="text-xs text-slate-500">{{ $log->user->email }}</div>
                                    @endif
                                </td>
                                <td class="px-6 py-4">
                                    <span class="inline-flex items-center rounded-md bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-700 ring-1 ring-inset ring-indigo-700/10">
                                        {{ $log->action_label }}
                                    </span>
                                </td>
                                <td class="px-6 py-4 text-xs text-slate-700">
                                    {{ $log->target_label ?? '—' }}
                                </td>
                                <td class="px-6 py-4 text-xs font-mono text-slate-500">{{ $log->ip_address ?? '—' }}</td>
                                <td class="px-6 py-4 text-xs text-slate-600 max-w-xs">
                                    @if(! empty($log->formatted_meta))
                                        <div class="space-y-0.5">
                                            @foreach($log->formatted_meta as $item)
                                                <div>
                                                    <span class="font-medium text-slate-700">{{ $item['label'] }}:</span>
                                                    <span class="text-slate-600">{{ $item['value'] }}</span>
                                                </div>
                                            @endforeach
                                        </div>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-6 py-8 text-center text-sm text-slate-500">No audit records found matching your criteria.</td>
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
