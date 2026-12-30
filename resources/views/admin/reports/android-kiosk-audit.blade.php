<x-layouts.admin>
    <x-slot:title>Android Kiosk &amp; Policy Audit</x-slot:title>

    <div class="space-y-6">
        <div class="sm:flex sm:items-center sm:justify-between">
            <h1 class="text-2xl font-bold tracking-tight text-slate-900">Android Kiosk &amp; Policy Audit</h1>
            <a href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 shadow-xs ring-1 ring-inset ring-slate-300 hover:bg-slate-50">
                Export CSV
            </a>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
            <form method="GET" action="{{ route('admin.reports.android-kiosk-audit') }}" class="grid grid-cols-1 gap-4 sm:grid-cols-4">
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
                    <label class="block text-xs font-medium text-slate-700">Action</label>
                    <select name="action" class="mt-1 block w-full rounded-lg border-slate-300 py-1.5 text-sm">
                        <option value="">All Actions</option>
                        @foreach(['android_policy.kiosk_recovery_issued', 'android_policy.kiosk_exited', 'android_policy.kiosk_deactivation_requested', 'android_policy.published', 'android_policy.rolled_back', 'android_policy.result'] as $act)
                            <option value="{{ $act }}" {{ request('action') === $act ? 'selected' : '' }}>{{ $act }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700">From</label>
                    <input type="date" name="from" value="{{ request('from') }}" class="mt-1 block w-full rounded-lg border-slate-300 py-1.5 text-sm">
                </div>
                <div class="flex items-end gap-2">
                    <button type="submit" class="w-full rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white hover:bg-indigo-500">Filter</button>
                    <a href="{{ route('admin.reports.android-kiosk-audit') }}" class="rounded-lg bg-slate-100 px-3 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-200">Reset</a>
                </div>
            </form>
        </div>

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                    <thead class="bg-slate-50 text-xs font-medium uppercase tracking-wider text-slate-500">
                        <tr>
                            <th class="px-6 py-3">Action</th>
                            <th class="px-6 py-3">Actor</th>
                            <th class="px-6 py-3">Target</th>
                            <th class="px-6 py-3">Metadata</th>
                            <th class="px-6 py-3">Timestamp</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 text-slate-700">
                        @forelse($records as $rec)
                            <tr>
                                <td class="px-6 py-4 text-xs font-semibold">{{ $rec->action }}</td>
                                <td class="px-6 py-4 text-xs">{{ $rec->user?->name ?? 'System' }}</td>
                                <td class="px-6 py-4 text-xs">{{ $rec->target_type }} #{{ $rec->target_id }}</td>
                                <td class="px-6 py-4 text-xs font-mono">{{ json_encode($rec->meta ?? []) }}</td>
                                <td class="px-6 py-4 text-xs">{{ \App\Support\DashboardTime::format($rec->created_at) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-6 py-8 text-center text-sm text-slate-500">No Android kiosk audit records found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="border-t border-slate-200 px-6 py-3">
                {{ $records->links() }}
            </div>
        </div>
    </div>
</x-layouts.admin>
