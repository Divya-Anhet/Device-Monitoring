@php
    $selectClasses = 'rounded-lg border-0 bg-white px-3 py-2 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 focus:ring-2 focus:ring-inset focus:ring-indigo-600';
    $locationOptions = ($filters['zone'] ?? null) !== null ? ($zones[$filters['zone']] ?? []) : [];
    $hasFilters = filled($filters['zone'] ?? null) || filled($filters['location'] ?? null) || filled($filters['status'] ?? null);
@endphp

<!-- Devices by zone and location -->
<div class="rounded-xl bg-white shadow-xs border border-slate-200">
    <div class="flex flex-col gap-4 border-b border-slate-200 px-6 py-4 lg:flex-row lg:items-center lg:justify-between">
        <h3 class="text-base font-semibold text-slate-900">Devices</h3>

        <form method="GET" action="{{ url()->current() }}" class="flex flex-wrap items-center gap-2">
            <select
                name="zone"
                aria-label="Filter by zone"
                class="{{ $selectClasses }}"
                onchange="this.form.elements['location'].value = ''; this.form.submit();"
            >
                <option value="">All zones</option>
                @foreach (array_keys($zones) as $zoneName)
                    <option value="{{ $zoneName }}" {{ ($filters['zone'] ?? null) === (string) $zoneName ? 'selected' : '' }}>{{ $zoneName }}</option>
                @endforeach
            </select>

            <select
                name="location"
                aria-label="Filter by location"
                class="{{ $selectClasses }} disabled:opacity-50"
                {{ empty($locationOptions) ? 'disabled' : '' }}
                onchange="this.form.submit();"
            >
                <option value="">{{ empty($locationOptions) ? 'Pick a zone first' : 'All locations' }}</option>
                @foreach ($locationOptions as $locationName)
                    <option value="{{ $locationName }}" {{ ($filters['location'] ?? null) === $locationName ? 'selected' : '' }}>{{ $locationName }}</option>
                @endforeach
            </select>

            <select name="status" aria-label="Filter by status" class="{{ $selectClasses }}" onchange="this.form.submit();">
                <option value="">Any status</option>
                <option value="online" {{ ($filters['status'] ?? null) === 'online' ? 'selected' : '' }}>Online</option>
                <option value="offline" {{ ($filters['status'] ?? null) === 'offline' ? 'selected' : '' }}>Offline</option>
                <option value="locked" {{ ($filters['status'] ?? null) === 'locked' ? 'selected' : '' }}>Locked</option>
            </select>

            @if ($hasFilters)
                <a href="{{ url()->current() }}" class="text-sm font-medium text-indigo-600 hover:text-indigo-500">Clear filters</a>
            @endif
        </form>
    </div>

    <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
            <thead class="bg-slate-50 text-xs font-medium text-slate-500">
                <tr>
                    <th scope="col" class="px-6 py-3">Device</th>
                    <th scope="col" class="px-6 py-3">Employee</th>
                    <th scope="col" class="px-6 py-3">Zone</th>
                    <th scope="col" class="px-6 py-3">Location</th>
                    <th scope="col" class="px-6 py-3">Status</th>
                    <th scope="col" class="px-6 py-3">Last seen</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($devices as $device)
                    <tr>
                        <td class="px-6 py-3">
                            <p class="font-medium text-slate-900">{{ $device->name }}</p>
                            <p class="text-xs text-slate-500">{{ $device->device_uid }}</p>
                        </td>
                        <td class="px-6 py-3">
                            @if ($device->employee)
                                <p class="text-slate-900">{{ $device->employee->name }}</p>
                                <p class="text-xs text-slate-500">{{ $device->employee->employee_id }} • {{ $device->employee->department }}</p>
                            @else
                                <span class="text-slate-400">Unassigned</span>
                            @endif
                        </td>
                        <td class="px-6 py-3 text-slate-700">{{ $device->assignedZone?->name ?? $device->zone ?? '—' }}</td>
                        <td class="px-6 py-3 text-slate-700">{{ $device->assignedLocation?->name ?? $device->location ?? '—' }}</td>
                        <td class="px-6 py-3">
                            <div class="flex flex-wrap items-center gap-1.5">
                                @if ($device->isOnline())
                                    <span class="inline-flex items-center gap-1.5 rounded-md bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700">
                                        <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span> Online
                                    </span>
                                @else
                                    <span class="inline-flex items-center gap-1.5 rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-600">
                                        <span class="h-1.5 w-1.5 rounded-full bg-slate-400"></span> Offline
                                    </span>
                                @endif

                                @if ($device->admin_locked)
                                    <span class="inline-flex items-center rounded-md bg-rose-50 px-2 py-0.5 text-xs font-medium text-rose-700">Admin locked</span>
                                @elseif ($device->locked_state)
                                    <span class="inline-flex items-center rounded-md bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700">Locked</span>
                                @endif
                            </div>
                        </td>
                        <td class="px-6 py-3 whitespace-nowrap text-slate-500">
                            {{ $device->last_seen_at?->diffForHumans() ?? 'Never' }}
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-6 py-10 text-center text-sm text-slate-500">
                            {{ $hasFilters ? 'No devices match these filters.' : 'No enrolled devices yet.' }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($devices->hasPages())
        <div class="border-t border-slate-200 px-6 py-3">
            {{ $devices->links() }}
        </div>
    @endif
</div>
