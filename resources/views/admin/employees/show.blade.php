<x-layouts.admin :title="'Employee: ' . $employee->name . ' - ' . config('app.name')" headerTitle="Employee Details">
    <div class="max-w-5xl mx-auto space-y-6">
        <!-- Top Navigation -->
        <div class="flex items-center justify-between">
            <a href="{{ route('admin.employees.index') }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-slate-800 transition">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18" />
                </svg>
                Back to Employee Directory
            </a>

            <div class="flex items-center gap-2">
                <a
                    href="{{ route('admin.employees.edit', $employee) }}"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 shadow-xs transition"
                >
                    <svg class="h-4 w-4 text-slate-500" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931zm0 0L19.5 7.125M18 14v4.75A2.25 2.25 0 0115.75 21H5.25A2.25 2.25 0 013 18.75V8.25A2.25 2.25 0 015.25 6H10" />
                    </svg>
                    Edit Details
                </a>

                <form method="POST" action="{{ route('admin.employees.toggle-status', $employee) }}" class="inline">
                    @csrf
                    @method('PATCH')
                    <button
                        type="submit"
                        class="inline-flex items-center gap-1.5 rounded-lg border px-3.5 py-2 text-sm font-medium shadow-xs transition {{ $employee->isActive() ? 'border-amber-300 bg-amber-50 text-amber-700 hover:bg-amber-100' : 'border-emerald-300 bg-emerald-50 text-emerald-700 hover:bg-emerald-100' }}"
                    >
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M5.636 5.636a9 9 0 1012.728 0M12 3v9" />
                        </svg>
                        {{ $employee->isActive() ? 'Deactivate Employee' : 'Activate Employee' }}
                    </button>
                </form>

                <form method="POST" action="{{ route('admin.employees.destroy', $employee) }}" onsubmit="return confirm('Delete this employee? This action cannot be undone.');" class="inline">
                    @csrf
                    @method('DELETE')
                    <button
                        type="submit"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2 text-sm font-medium text-rose-700 hover:bg-rose-100 shadow-xs transition"
                    >
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 01-2.244 2.077H8.084a2.25 2.25 0 01-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 00-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 00-7.5 0" />
                        </svg>
                        Delete Employee
                    </button>
                </form>
            </div>
        </div>

        <!-- Profile Hero Header -->
        <div class="rounded-xl bg-white p-6 shadow-xs border border-slate-200">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div class="flex items-center gap-4">
                    <div class="flex h-16 w-16 shrink-0 items-center justify-center rounded-2xl bg-indigo-50 font-bold text-xl text-indigo-700 border border-indigo-100">
                        {{ strtoupper(substr($employee->name, 0, 1)) }}
                    </div>
                    <div>
                        <div class="flex items-center gap-3">
                            <h1 class="text-2xl font-bold tracking-tight text-slate-900">{{ $employee->name }}</h1>
                            @if ($employee->isActive())
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-medium text-emerald-700 ring-1 ring-inset ring-emerald-600/20">
                                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                    Active
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-600 ring-1 ring-inset ring-slate-500/20">
                                    <span class="h-1.5 w-1.5 rounded-full bg-slate-400"></span>
                                    Inactive
                                </span>
                            @endif
                        </div>
                        <p class="text-sm text-slate-500 mt-1">
                            {{ $employee->designation }} • <span class="text-slate-700 font-medium">{{ $employee->department }}</span>
                        </p>
                    </div>
                </div>

                <div class="sm:text-right">
                    <span class="text-xs uppercase tracking-wider text-slate-400 font-semibold block">Employee ID</span>
                    <span class="font-mono text-lg font-bold text-slate-900 block mt-0.5">{{ $employee->employee_id }}</span>
                </div>
            </div>
        </div>

        <!-- Two Columns: Information Details & Device Associations -->
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <!-- Information Grid (Span 2) -->
            <div class="lg:col-span-2 rounded-xl bg-white shadow-xs border border-slate-200 overflow-hidden">
                <div class="border-b border-slate-200 px-6 py-4">
                    <h2 class="text-base font-semibold text-slate-900">Personal & Employment Information</h2>
                </div>

                <div class="px-6 py-5">
                    <dl class="grid grid-cols-1 gap-y-4 gap-x-6 sm:grid-cols-2 text-sm">
                        <div class="pb-3 border-b border-slate-100">
                            <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Employee ID</dt>
                            <dd class="mt-1 font-mono font-medium text-slate-900">{{ $employee->employee_id }}</dd>
                        </div>

                        <div class="pb-3 border-b border-slate-100">
                            <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Full Name</dt>
                            <dd class="mt-1 font-medium text-slate-900">{{ $employee->name }}</dd>
                        </div>

                        <div class="pb-3 border-b border-slate-100">
                            <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Email Address</dt>
                            <dd class="mt-1 font-medium text-slate-900">{{ $employee->email }}</dd>
                        </div>

                        <div class="pb-3 border-b border-slate-100">
                            <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Contact Number</dt>
                            <dd class="mt-1 font-medium text-slate-900">{{ $employee->contact_number ?: 'Not provided' }}</dd>
                        </div>

                        <div class="pb-3 border-b border-slate-100 sm:border-b-0">
                            <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Department</dt>
                            <dd class="mt-1 font-medium text-slate-900">{{ $employee->department }}</dd>
                        </div>

                        <div class="pb-3 border-b border-slate-100 sm:border-b-0">
                            <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Designation</dt>
                            <dd class="mt-1 font-medium text-slate-900">{{ $employee->designation }}</dd>
                        </div>

                        <div class="pt-3 sm:border-t sm:border-slate-100">
                            <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Joining Date</dt>
                            <dd class="mt-1 font-medium text-slate-900">{{ $employee->joining_date ? $employee->joining_date->format('F d, Y') : '—' }}</dd>
                        </div>

                        <div class="pt-3 sm:border-t sm:border-slate-100">
                            <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Employment Status</dt>
                            <dd class="mt-1 font-medium {{ $employee->isActive() ? 'text-emerald-600' : 'text-slate-600' }}">
                                {{ ucfirst($employee->status) }}
                            </dd>
                        </div>
                    </dl>
                </div>
            </div>

            <!-- Side Card: Metadata & Assigned Devices -->
            <div class="space-y-6">
                <!-- System Timestamps Card -->
                <div class="rounded-xl bg-white shadow-xs border border-slate-200 p-6">
                    <h3 class="text-sm font-semibold uppercase tracking-wider text-slate-500 mb-4">Record Metadata</h3>
                    <dl class="space-y-3 text-xs">
                        <div class="flex items-center justify-between">
                            <dt class="text-slate-400">Record Created</dt>
                            <dd class="font-medium text-slate-700">{{ \App\Support\DashboardTime::format($employee->created_at) }}</dd>
                        </div>
                        <div class="flex items-center justify-between">
                            <dt class="text-slate-400">Last Modified</dt>
                            <dd class="font-medium text-slate-700">{{ \App\Support\DashboardTime::format($employee->updated_at) }}</dd>
                        </div>
                    </dl>
                </div>

                <!-- Bound Devices Card -->
                <div class="rounded-xl bg-white shadow-xs border border-slate-200 p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="text-sm font-semibold text-slate-900">Assigned Devices</h3>
                        <span class="rounded bg-slate-100 px-2 py-0.5 text-xs text-slate-600 font-medium">
                            {{ $employee->devices->count() }} {{ Str::plural('device', $employee->devices->count()) }}
                        </span>
                    </div>

                    @if ($employee->devices->isNotEmpty())
                        <div class="space-y-3">
                            @foreach ($employee->devices as $device)
                                <div class="flex items-center justify-between p-3 rounded-lg border border-slate-100 bg-slate-50/70 hover:bg-slate-50 transition">
                                    <div class="flex items-center gap-2.5 min-w-0">
                                        <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg {{ $device->platform === 'windows' ? 'bg-sky-50 text-sky-600' : 'bg-emerald-50 text-emerald-600' }}">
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
                                        <div class="min-w-0 truncate">
                                            <a href="{{ route('admin.devices.show', $device) }}" class="text-xs font-semibold text-slate-900 hover:text-indigo-600 truncate block">
                                                {{ $device->name }}
                                            </a>
                                            <span class="font-mono text-[10px] text-slate-500 block truncate">{{ $device->device_uid }}</span>
                                        </div>
                                    </div>
                                    <div class="shrink-0 text-right">
                                        @if ($device->isEnrolled())
                                            <span class="inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-medium text-emerald-700 ring-1 ring-inset ring-emerald-600/20">
                                                Enrolled
                                            </span>
                                        @elseif ($device->isPending())
                                            <span class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-medium text-amber-700 ring-1 ring-inset ring-amber-600/20">
                                                Pending
                                            </span>
                                        @else
                                            <span class="inline-flex items-center rounded-full bg-rose-50 px-2 py-0.5 text-[10px] font-medium text-rose-700 ring-1 ring-inset ring-rose-600/20">
                                                Revoked
                                            </span>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <div class="flex flex-col items-center justify-center py-6 text-center">
                            <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-slate-100 text-slate-400 mb-3">
                                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" />
                                </svg>
                            </div>
                            <p class="text-xs font-medium text-slate-800">No devices enrolled yet</p>
                            <p class="mt-1 text-xs text-slate-400">
                                Provision a Windows or Android device for this employee to start monitoring.
                            </p>
                        </div>
                    @endif

                    <div class="mt-4 pt-3 border-t border-slate-100">
                        <a
                            href="{{ route('admin.devices.create', ['employee_id' => $employee->id]) }}"
                            class="flex w-full items-center justify-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 transition"
                        >
                            <svg class="h-3.5 w-3.5 text-slate-500" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                            </svg>
                            Provision New Device
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</x-layouts.admin>
