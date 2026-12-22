<x-layouts.admin :title="'Screen Time Report - ' . config('app.name')" headerTitle="Screen Time Report">
    <div class="max-w-6xl mx-auto space-y-6">
        <form method="GET" class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs flex flex-wrap items-end gap-3">
            <div>
                <label class="block text-xs font-medium text-slate-700 mb-1">Device</label>
                <select name="device_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    <option value="">All Devices</option>
                    @foreach ($devices as $dev)
                        <option value="{{ $dev->id }}" @selected(request('device_id') == $dev->id)>{{ $dev->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-700 mb-1">Employee</label>
                <select name="employee_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    <option value="">All Employees</option>
                    @foreach ($employees as $emp)
                        <option value="{{ $emp->id }}" @selected(request('employee_id') == $emp->id)>{{ $emp->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-700 mb-1">From</label>
                <input type="date" name="from" value="{{ request('from') }}" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-700 mb-1">To</label>
                <input type="date" name="to" value="{{ request('to') }}" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </div>
            <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white">Filter</button>
            <a href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700">Export CSV</a>
        </form>

        <div class="rounded-xl border border-slate-200 bg-white shadow-xs overflow-hidden">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500">
                    <tr>
                        <th class="px-4 py-3">Device</th>
                        <th class="px-4 py-3">Platform</th>
                        <th class="px-4 py-3">Employee</th>
                        <th class="px-4 py-3">Measurement</th>
                        <th class="px-4 py-3">Total Seconds</th>
                        <th class="px-4 py-3">Events</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($records as $row)
                        <tr>
                            <td class="px-4 py-3 font-medium">{{ $row->device_name }} <span class="text-xs text-slate-400">{{ $row->device_uid }}</span></td>
                            <td class="px-4 py-3 uppercase text-xs">{{ $row->platform }}</td>
                            <td class="px-4 py-3">{{ $row->employee_name ?? 'Unassigned' }}</td>
                            <td class="px-4 py-3 text-xs text-slate-600">{{ $row->platform === 'android' ? 'Screen-on time (no true idle)' : 'Active foreground time' }}</td>
                            <td class="px-4 py-3 font-semibold">{{ (int) $row->total_seconds }}s</td>
                            <td class="px-4 py-3">{{ (int) $row->event_count }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-8 text-center text-slate-500">No screen time records found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $records->links() }}
    </div>
</x-layouts.admin>
