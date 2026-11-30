<x-layouts.admin :title="'Devices - ' . config('app.name')" headerTitle="Device Inventory">
    <div class="space-y-6">
        <!-- Header & Action Row -->
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-slate-900">Device Inventory & Enrollment</h1>
                <p class="text-sm text-slate-500 mt-1">Manage workstation and mobile device enrollments, hardware telemetry, and employee associations.</p>
            </div>
            <div>
                <a
                    href="{{ route('admin.devices.create') }}"
                    class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 transition"
                >
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                    </svg>
                    Enroll New Device
                </a>
            </div>
        </div>

        <!-- Metric / Filter Pills -->
        <div class="flex flex-wrap items-center gap-2 border-b border-slate-200 pb-4">
            <a
                href="{{ route('admin.devices.index', array_filter(['search' => $search, 'platform' => $platform])) }}"
                class="inline-flex items-center gap-2 rounded-lg px-3 py-1.5 text-xs font-medium {{ empty($status) ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200' }} transition"
            >
                All Devices
                <span class="rounded-full px-1.5 py-0.2 {{ empty($status) ? 'bg-slate-800 text-slate-200' : 'bg-slate-200 text-slate-700' }}">{{ $counts['total'] }}</span>
            </a>
            <a
                href="{{ route('admin.devices.index', array_filter(['status' => 'enrolled', 'search' => $search, 'platform' => $platform])) }}"
                class="inline-flex items-center gap-2 rounded-lg px-3 py-1.5 text-xs font-medium {{ $status === 'enrolled' ? 'bg-emerald-600 text-white' : 'bg-emerald-50 text-emerald-700 hover:bg-emerald-100' }} transition"
            >
                Enrolled
                <span class="rounded-full px-1.5 py-0.2 {{ $status === 'enrolled' ? 'bg-emerald-700 text-white' : 'bg-emerald-200 text-emerald-800' }}">{{ $counts['enrolled'] }}</span>
            </a>
            <a
                href="{{ route('admin.devices.index', array_filter(['status' => 'pending', 'search' => $search, 'platform' => $platform])) }}"
                class="inline-flex items-center gap-2 rounded-lg px-3 py-1.5 text-xs font-medium {{ $status === 'pending' ? 'bg-amber-600 text-white' : 'bg-amber-50 text-amber-700 hover:bg-amber-100' }} transition"
            >
                Pending Handshake
                <span class="rounded-full px-1.5 py-0.2 {{ $status === 'pending' ? 'bg-amber-700 text-white' : 'bg-amber-200 text-amber-800' }}">{{ $counts['pending'] }}</span>
            </a>
            <a
                href="{{ route('admin.devices.index', array_filter(['status' => 'revoked', 'search' => $search, 'platform' => $platform])) }}"
                class="inline-flex items-center gap-2 rounded-lg px-3 py-1.5 text-xs font-medium {{ $status === 'revoked' ? 'bg-rose-600 text-white' : 'bg-rose-50 text-rose-700 hover:bg-rose-100' }} transition"
            >
                Revoked
                <span class="rounded-full px-1.5 py-0.2 {{ $status === 'revoked' ? 'bg-rose-700 text-white' : 'bg-rose-200 text-rose-800' }}">{{ $counts['revoked'] }}</span>
            </a>
        </div>

        <!-- Search & Platform Filter Bar -->
        <div class="rounded-xl bg-white p-4 shadow-xs border border-slate-200">
            <form method="GET" action="{{ route('admin.devices.index') }}" class="flex flex-col gap-3 sm:flex-row sm:items-center">
                @if ($status)
                    <input type="hidden" name="status" value="{{ $status }}">
                @endif

                <div class="relative flex-1">
                    <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-slate-400">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z" />
                        </svg>
                    </div>
                    <input
                        type="text"
                        name="search"
                        value="{{ $search }}"
                        placeholder="Search by device name, UID, hardware UUID, serial, or employee..."
                        class="block w-full rounded-lg border-0 bg-slate-50 py-2 pl-9 pr-3 text-sm text-slate-900 ring-1 ring-inset ring-slate-200 placeholder:text-slate-400 focus:bg-white focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                    >
                </div>

                <div class="w-full sm:w-48">
                    <select
                        name="platform"
                        class="block w-full rounded-lg border-0 bg-slate-50 py-2 px-3 text-sm text-slate-900 ring-1 ring-inset ring-slate-200 focus:bg-white focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                    >
                        <option value="">All Platforms</option>
                        <option value="windows" {{ $platform === 'windows' ? 'selected' : '' }}>Windows 10/11</option>
                        <option value="android" {{ $platform === 'android' ? 'selected' : '' }}>Android</option>
                    </select>
                </div>

                <div class="flex items-center gap-2">
                    <button
                        type="submit"
                        class="inline-flex items-center justify-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 transition"
                    >
                        Filter
                    </button>
                    @if ($search || $platform || $status)
                        <a
                            href="{{ route('admin.devices.index') }}"
                            class="inline-flex items-center justify-center rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-50 transition"
                        >
                            Reset
                        </a>
                    @endif
                </div>
            </form>
        </div>

        <!-- Devices Table Card -->
        <div class="overflow-hidden rounded-xl bg-white shadow-xs border border-slate-200">
            @if ($devices->isNotEmpty())
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                        <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wider text-slate-500">
                            <tr>
                                <th scope="col" class="px-6 py-3.5">Device</th>
                                <th scope="col" class="px-6 py-3.5">Platform & OS</th>
                                <th scope="col" class="px-6 py-3.5">Assigned Employee</th>
                                <th scope="col" class="px-6 py-3.5">Hardware Identifier</th>
                                <th scope="col" class="px-6 py-3.5">Status</th>
                                <th scope="col" class="px-6 py-3.5">Telemetry / Last Seen</th>
                                <th scope="col" class="px-6 py-3.5 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200 bg-white">
                            @foreach ($devices as $device)
                                <tr class="hover:bg-slate-50/80 transition">
                                    <td class="whitespace-nowrap px-6 py-4">
                                        <div class="flex items-center gap-3">
                                            <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg {{ $device->platform === 'windows' ? 'bg-sky-50 text-sky-600 border border-sky-100' : 'bg-emerald-50 text-emerald-600 border border-emerald-100' }}">
                                                @if ($device->platform === 'windows')
                                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 01-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0115 18.257V17.25m6-12V15a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 15V5.25m18 0A2.25 2.25 0 0018.75 3H5.25A2.25 2.25 0 003 5.25m18 0H3" />
                                                    </svg>
                                                @else
                                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z" />
                                                    </svg>
                                                @endif
                                            </div>
                                            <div>
                                                <a href="{{ route('admin.devices.show', $device) }}" class="font-medium text-slate-900 hover:text-indigo-600 transition">
                                                    {{ $device->name }}
                                                </a>
                                                <span class="font-mono text-xs text-slate-500 block">{{ $device->device_uid }}</span>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4">
                                        <span class="inline-flex items-center gap-1.5 font-medium text-slate-800 text-xs capitalize">
                                            {{ $device->platform }}
                                        </span>
                                        <p class="text-xs text-slate-500 truncate max-w-xs">
                                            {{ $device->os_name ? $device->os_name . ' (' . $device->os_version . ')' : 'Pending handshake' }}
                                        </p>
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4">
                                        @if ($device->employee)
                                            <a href="{{ route('admin.employees.show', $device->employee) }}" class="font-medium text-slate-900 hover:text-indigo-600 transition text-xs">
                                                {{ $device->employee->name }}
                                            </a>
                                            <span class="font-mono text-xs text-slate-500 block">{{ $device->employee->employee_id }}</span>
                                        @else
                                            <span class="text-xs text-slate-400">Unassigned</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4 text-xs font-mono text-slate-600">
                                        @if ($device->hardware_uuid)
                                            <span class="truncate block max-w-[140px]" title="{{ $device->hardware_uuid }}">{{ $device->hardware_uuid }}</span>
                                        @else
                                            <span class="italic text-slate-400">Awaiting client agent</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4">
                                        @if ($device->isEnrolled())
                                            <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700 ring-1 ring-inset ring-emerald-600/20">
                                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                                Enrolled
                                            </span>
                                        @elseif ($device->isPending())
                                            <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-700 ring-1 ring-inset ring-amber-600/20">
                                                <span class="h-1.5 w-1.5 rounded-full bg-amber-400 animate-pulse"></span>
                                                Pending Setup
                                            </span>
                                        @else
                                            <span class="inline-flex items-center gap-1.5 rounded-full bg-rose-50 px-2.5 py-1 text-xs font-medium text-rose-700 ring-1 ring-inset ring-rose-600/20">
                                                <span class="h-1.5 w-1.5 rounded-full bg-rose-400"></span>
                                                Revoked
                                            </span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4 text-xs text-slate-600">
                                        @if ($device->isOnline())
                                            <div class="flex items-center gap-1.5 text-emerald-600 font-medium">
                                                <span class="h-2 w-2 rounded-full bg-emerald-500"></span>
                                                Online ({{ $device->last_seen_at->diffForHumans() }})
                                            </div>
                                        @elseif ($device->last_seen_at)
                                            <div class="text-slate-500">
                                                Offline (Last seen {{ $device->last_seen_at->diffForHumans() }})
                                            </div>
                                        @else
                                            <span class="text-slate-400 italic">No telemetry yet</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4 text-right text-xs">
                                        <div class="flex items-center justify-end gap-2">
                                            <a
                                                href="{{ route('admin.devices.show', $device) }}"
                                                class="rounded-md border border-slate-200 bg-white px-2.5 py-1.5 font-medium text-slate-700 hover:bg-slate-50 transition"
                                            >
                                                Details
                                            </a>
                                            @if (! $device->isRevoked())
                                                <form method="POST" action="{{ route('admin.devices.revoke', $device) }}" onsubmit="return confirm('Revoke this device enrollment? Client agent access will be immediately terminated.');" class="inline">
                                                    @csrf
                                                    <button
                                                        type="submit"
                                                        class="rounded-md border border-rose-200 bg-white px-2.5 py-1.5 font-medium text-rose-700 hover:bg-rose-50 transition"
                                                    >
                                                        Revoke
                                                    </button>
                                                </form>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($devices->hasPages())
                    <div class="border-t border-slate-200 bg-white px-6 py-4">
                        {{ $devices->links() }}
                    </div>
                @endif
            @else
                <!-- Empty State -->
                <div class="flex flex-col items-center justify-center py-16 px-4 text-center">
                    <div class="flex h-14 w-14 items-center justify-center rounded-2xl bg-slate-100 text-slate-400 mb-4 ring-1 ring-slate-200">
                        <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 01-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0115 18.257V17.25m6-12V15a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 15V5.25m18 0A2.25 2.25 0 0018.75 3H5.25A2.25 2.25 0 003 5.25m18 0H3" />
                        </svg>
                    </div>

                    @if ($search || $platform || $status)
                        <h3 class="text-base font-semibold text-slate-900">No matching devices found</h3>
                        <p class="mt-1 max-w-sm text-xs text-slate-500">
                            We couldn't find any devices matching your search filters. Try clearing or broadening your search criteria.
                        </p>
                        <div class="mt-5">
                            <a
                                href="{{ route('admin.devices.index') }}"
                                class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 transition"
                            >
                                Clear Filters
                            </a>
                        </div>
                    @else
                        <h3 class="text-base font-semibold text-slate-900">No devices enrolled yet</h3>
                        <p class="mt-1 max-w-sm text-xs text-slate-500">
                            Provision a new Windows 10/11 workstation or Android device enrollment token to start tracking compliance.
                        </p>
                        <div class="mt-5">
                            <a
                                href="{{ route('admin.devices.create') }}"
                                class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 transition"
                            >
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                                </svg>
                                Enroll First Device
                            </a>
                        </div>
                    @endif
                </div>
            @endif
        </div>
    </div>
</x-layouts.admin>
