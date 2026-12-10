<x-layouts.admin :title="'Employees - ' . config('app.name')" headerTitle="Employee Directory">
    <div class="space-y-6">
        <!-- Header & Action Row -->
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-slate-900">Employee Directory</h1>
            </div>
            <div>
                <a
                    href="{{ route('admin.employees.create') }}"
                    class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 transition"
                >
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                    </svg>
                    Add New Employee
                </a>
            </div>
        </div>

        <!-- Metric / Filter Pills -->
        <div class="flex flex-wrap items-center gap-2 border-b border-slate-200 pb-4">
            <a
                href="{{ route('admin.employees.index', array_filter(['search' => $search])) }}"
                class="inline-flex items-center gap-2 rounded-lg px-3 py-1.5 text-xs font-medium {{ empty($status) ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200' }} transition"
            >
                All Employees
                <span class="rounded-full px-1.5 py-0.2 {{ empty($status) ? 'bg-slate-800 text-slate-200' : 'bg-slate-200 text-slate-700' }}">{{ $counts['total'] }}</span>
            </a>
            <a
                href="{{ route('admin.employees.index', array_filter(['status' => 'active', 'search' => $search])) }}"
                class="inline-flex items-center gap-2 rounded-lg px-3 py-1.5 text-xs font-medium {{ $status === 'active' ? 'bg-emerald-600 text-white' : 'bg-emerald-50 text-emerald-700 hover:bg-emerald-100' }} transition"
            >
                Active
                <span class="rounded-full px-1.5 py-0.2 {{ $status === 'active' ? 'bg-emerald-700 text-white' : 'bg-emerald-200 text-emerald-800' }}">{{ $counts['active'] }}</span>
            </a>
            <a
                href="{{ route('admin.employees.index', array_filter(['status' => 'inactive', 'search' => $search])) }}"
                class="inline-flex items-center gap-2 rounded-lg px-3 py-1.5 text-xs font-medium {{ $status === 'inactive' ? 'bg-slate-700 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200' }} transition"
            >
                Inactive
                <span class="rounded-full px-1.5 py-0.2 {{ $status === 'inactive' ? 'bg-slate-800 text-slate-300' : 'bg-slate-200 text-slate-700' }}">{{ $counts['inactive'] }}</span>
            </a>
        </div>

        <!-- Search & Filter Bar -->
        <div class="rounded-xl bg-white p-4 shadow-xs border border-slate-200">
            <form method="GET" action="{{ route('admin.employees.index') }}" class="flex flex-col gap-3 sm:flex-row sm:items-center">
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
                        placeholder="Search by Employee ID, name, email, department, designation..."
                        class="block w-full rounded-lg border-0 bg-slate-50 py-2 pl-9 pr-3 text-sm text-slate-900 ring-1 ring-inset ring-slate-200 placeholder:text-slate-400 focus:bg-white focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                    >
                </div>

                <div class="flex items-center gap-2">
                    <button
                        type="submit"
                        class="inline-flex items-center justify-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 transition"
                    >
                        Search
                    </button>
                    @if ($search || $status)
                        <a
                            href="{{ route('admin.employees.index') }}"
                            class="inline-flex items-center justify-center rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-50 transition"
                        >
                            Reset Filters
                        </a>
                    @endif
                </div>
            </form>
        </div>

        <!-- Employees Table Card -->
        <div class="overflow-hidden rounded-xl bg-white shadow-xs border border-slate-200">
            @if ($employees->isNotEmpty())
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                        <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wider text-slate-500">
                            <tr>
                                <th scope="col" class="px-6 py-3.5">Employee ID</th>
                                <th scope="col" class="px-6 py-3.5">Employee</th>
                                <th scope="col" class="px-6 py-3.5">Department & Role</th>
                                <th scope="col" class="px-6 py-3.5">Contact Number</th>
                                <th scope="col" class="px-6 py-3.5">Joining Date</th>
                                <th scope="col" class="px-6 py-3.5">Status</th>
                                <th scope="col" class="px-6 py-3.5 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200 bg-white">
                            @foreach ($employees as $employee)
                                <tr class="hover:bg-slate-50/80 transition">
                                    <td class="whitespace-nowrap px-6 py-4 font-mono font-semibold text-slate-900">
                                        {{ $employee->employee_id }}
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4">
                                        <div class="flex items-center gap-3">
                                            <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-slate-100 font-semibold text-xs text-slate-700 border border-slate-200">
                                                {{ strtoupper(substr($employee->name, 0, 1)) }}
                                            </div>
                                            <div>
                                                <a href="{{ route('admin.employees.show', $employee) }}" class="font-medium text-slate-900 hover:text-indigo-600 transition">
                                                    {{ $employee->name }}
                                                </a>
                                                <p class="text-xs text-slate-500">{{ $employee->email }}</p>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4">
                                        <p class="font-medium text-slate-800">{{ $employee->department }}</p>
                                        <p class="text-xs text-slate-500">{{ $employee->designation }}</p>
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4 text-slate-600">
                                        {{ $employee->contact_number ?: '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4 text-slate-600">
                                        {{ $employee->joining_date ? $employee->joining_date->format('M d, Y') : '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4">
                                        @if ($employee->isActive())
                                            <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700 ring-1 ring-inset ring-emerald-600/20">
                                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                                Active
                                            </span>
                                        @else
                                            <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-600 ring-1 ring-inset ring-slate-500/20">
                                                <span class="h-1.5 w-1.5 rounded-full bg-slate-400"></span>
                                                Inactive
                                            </span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4 text-right text-xs">
                                        <div
                                            class="relative inline-block text-left"
                                            x-data="{ open: false, top: 0, right: 0 }"
                                            @click.outside="open = false"
                                            @keydown.escape.window="open = false"
                                        >
                                            <button
                                                type="button"
                                                @click="const r = $el.getBoundingClientRect(); top = r.bottom + 6; right = window.innerWidth - r.right; open = !open"
                                                class="inline-flex h-8 w-8 items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-slate-800 transition focus:outline-none"
                                                aria-label="Actions"
                                            >
                                                <svg class="h-4 w-4" fill="currentColor" viewBox="0 0 20 20">
                                                    <path d="M10 3a1.5 1.5 0 110 3 1.5 1.5 0 010-3zm0 5.5a1.5 1.5 0 110 3 1.5 1.5 0 010-3zm0 5.5a1.5 1.5 0 110 3 1.5 1.5 0 010-3z" />
                                                </svg>
                                            </button>

                                            <div
                                                x-show="open"
                                                x-transition.opacity.duration.100ms
                                                x-cloak
                                                :style="`position: fixed; top: ${top}px; right: ${right}px;`"
                                                class="z-50 w-36 rounded-lg bg-white py-1 text-left shadow-lg ring-1 ring-slate-900/10"
                                            >
                                                <a
                                                    href="{{ route('admin.employees.show', $employee) }}"
                                                    class="block px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 transition"
                                                >
                                                    View
                                                </a>
                                                <a
                                                    href="{{ route('admin.employees.edit', $employee) }}"
                                                    class="block px-3.5 py-2 text-xs font-medium text-indigo-600 hover:bg-indigo-50 transition"
                                                >
                                                    Edit
                                                </a>
                                                <form method="POST" action="{{ route('admin.employees.toggle-status', $employee) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <button
                                                        type="submit"
                                                        class="block w-full px-3.5 py-2 text-left text-xs font-medium transition {{ $employee->isActive() ? 'text-amber-700 hover:bg-amber-50' : 'text-emerald-700 hover:bg-emerald-50' }}"
                                                    >
                                                        {{ $employee->isActive() ? 'Deactivate' : 'Activate' }}
                                                    </button>
                                                </form>
                                                <form method="POST" action="{{ route('admin.employees.destroy', $employee) }}" onsubmit="return confirm('Delete this employee? This action cannot be undone.');">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button
                                                        type="submit"
                                                        class="block w-full px-3.5 py-2 text-left text-xs font-medium text-rose-700 hover:bg-rose-50 transition"
                                                    >
                                                        Delete
                                                    </button>
                                                </form>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($employees->hasPages())
                    <div class="border-t border-slate-200 bg-white px-6 py-4">
                        {{ $employees->links() }}
                    </div>
                @endif
            @else
                <!-- Empty State -->
                <div class="flex flex-col items-center justify-center py-16 px-4 text-center">
                    <div class="flex h-14 w-14 items-center justify-center rounded-2xl bg-slate-100 text-slate-400 mb-4 ring-1 ring-slate-200">
                        <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 002.625.372 9.337 9.337 0 004.121-.952 4.125 4.125 0 00-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 018.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0111.964-3.07M12 6.375a3.375 3.375 0 11-6.75 0 3.375 3.375 0 016.75 0zm8.25 2.25a2.625 2.625 0 11-5.25 0 2.625 2.625 0 015.25 0z" />
                        </svg>
                    </div>

                    @if ($search || $status)
                        <h3 class="text-base font-semibold text-slate-900">No matching employees found</h3>
                        <p class="mt-1 max-w-sm text-xs text-slate-500">
                            We couldn't find any employees matching your search criteria. Try modifying your filters or search keywords.
                        </p>
                        <div class="mt-5">
                            <a
                                href="{{ route('admin.employees.index') }}"
                                class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 transition"
                            >
                                Clear All Filters
                            </a>
                        </div>
                    @else
                        <h3 class="text-base font-semibold text-slate-900">No employees registered yet</h3>
                        <p class="mt-1 max-w-sm text-xs text-slate-500">
                            Start setting up your workforce directory by adding the first employee to monitor assigned devices and compliance.
                        </p>
                        <div class="mt-5">
                            <a
                                href="{{ route('admin.employees.create') }}"
                                class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 transition"
                            >
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                                </svg>
                                Add First Employee
                            </a>
                        </div>
                    @endif
                </div>
            @endif
        </div>
    </div>
</x-layouts.admin>
