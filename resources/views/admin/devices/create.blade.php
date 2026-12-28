<x-layouts.admin :title="'Enroll Device - ' . config('app.name')" headerTitle="Enroll Device">
    <div class="max-w-4xl mx-auto space-y-6">
        <!-- Back Navigation -->
        <div>
            <a href="{{ route('admin.devices.index') }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-slate-800 transition">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18" />
                </svg>
                Back to Device Inventory
            </a>
        </div>

        <!-- Form Card -->
        <div class="rounded-xl bg-white shadow-xs border border-slate-200 overflow-hidden">
            <div class="border-b border-slate-200 px-6 py-5">
                <h1 class="text-xl font-bold tracking-tight text-slate-900">Provision Device Enrollment</h1>
                <p class="mt-1 text-xs text-slate-500">
                    Assign a device to an employee and generate a secure one-time enrollment token for the monitoring agent handshake.
                </p>
            </div>

            <!-- Form Validation Errors Banner -->
            @if ($errors->any())
                <div class="mx-6 mt-6 rounded-lg bg-rose-50 border border-rose-200 p-4">
                    <div class="flex items-start gap-2.5">
                        <svg class="h-5 w-5 text-rose-500 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                        <div>
                            <p class="text-sm font-semibold text-rose-800">Please correct the following errors:</p>
                            <ul class="mt-1 list-disc list-inside space-y-0.5 text-xs text-rose-700">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    </div>
                </div>
            @endif

            <form action="{{ route('admin.devices.store') }}" method="POST" class="p-6 space-y-6"
                  x-data="{ targetPlatform: @js(old('platform', 'windows')), managementMode: @js(old('management_mode', 'standard')) }">
                @csrf

                <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                    <!-- Assigned Employee -->
                    <div class="sm:col-span-2">
                        <label for="employee_id" class="block text-sm font-medium text-slate-700">
                            Assign to Employee <span class="text-rose-500">*</span>
                        </label>
                        <div class="mt-1.5">
                            <select
                                id="employee_id"
                                name="employee_id"
                                required
                                class="block w-full rounded-lg border-0 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                            >
                                <option value="">Select an employee...</option>
                                @foreach ($employees as $employee)
                                    <option
                                        value="{{ $employee->id }}"
                                        {{ old('employee_id', $selectedEmployeeId) == $employee->id ? 'selected' : '' }}
                                    >
                                        {{ $employee->name }} ({{ $employee->employee_id }} • {{ $employee->department }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        @error('employee_id')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Device Name -->
                    <div class="sm:col-span-2">
                        <label for="name" class="block text-sm font-medium text-slate-700">
                            Device Name / Hostname <span class="text-rose-500">*</span>
                        </label>
                        <div class="mt-1.5">
                            <input
                                type="text"
                                id="name"
                                name="name"
                                value="{{ old('name') }}"
                                required
                                placeholder="e.g. Workstation-Dev-01 or Pixel-8-Pro"
                                class="block w-full rounded-lg border-0 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 placeholder:text-slate-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                            >
                        </div>
                        <p class="mt-1 text-xs text-slate-400">A recognizable nickname or corporate asset label.</p>
                        @error('name')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Asset Code -->
                    <div class="sm:col-span-2">
                        <label for="asset_code" class="block text-sm font-medium text-slate-700">
                            Asset Code <span class="text-rose-500">*</span>
                        </label>
                        <div class="mt-1.5">
                            <input
                                type="text"
                                id="asset_code"
                                name="asset_code"
                                value="{{ old('asset_code') }}"
                                required
                                maxlength="50"
                                placeholder="e.g. AST-00123"
                                class="block w-full rounded-lg border-0 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 placeholder:text-slate-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                            >
                        </div>
                        @error('asset_code')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    @if ($zones->isNotEmpty())
                        @include('admin.devices.placement-fields')
                    @else
                        @include('admin.devices.partials.zone-location')
                    @endif

                    <!-- Platform Selection -->
                    <div class="sm:col-span-2">
                        <label class="block text-sm font-medium text-slate-700">
                            Target Operating Platform <span class="text-rose-500">*</span>
                        </label>
                        <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <!-- Windows Option -->
                            <label class="relative flex cursor-pointer rounded-xl border border-slate-200 bg-white p-4 shadow-xs focus:outline-none hover:border-indigo-500 has-checked:border-indigo-600 has-checked:ring-2 has-checked:ring-indigo-600 has-checked:bg-indigo-50/20">
                                <input
                                    type="radio"
                                    name="platform" x-model="targetPlatform"
                                    value="windows"
                                    class="sr-only"
                                    {{ old('platform', 'windows') === 'windows' ? 'checked' : '' }}
                                >
                                <div class="flex items-center gap-3">
                                    <div class="flex h-10 w-10 items-center justify-center rounded-lg bg-sky-100 text-sky-700 shrink-0">
                                        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 01-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0115 18.257V17.25m6-12V15a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 15V5.25m18 0A2.25 2.25 0 0018.75 3H5.25A2.25 2.25 0 003 5.25m18 0H3" />
                                        </svg>
                                    </div>
                                    <div>
                                        <span class="block text-sm font-semibold text-slate-900">Windows 10 / 11</span>
                                        <span class="block text-xs text-slate-500">Desktop, Workstation, or Enterprise Laptop</span>
                                    </div>
                                </div>
                            </label>

                            <!-- Android Option -->
                            <label class="relative flex cursor-pointer rounded-xl border border-slate-200 bg-white p-4 shadow-xs focus:outline-none hover:border-indigo-500 has-checked:border-indigo-600 has-checked:ring-2 has-checked:ring-indigo-600 has-checked:bg-indigo-50/20">
                                <input
                                    type="radio"
                                    name="platform" x-model="targetPlatform"
                                    value="android"
                                    class="sr-only"
                                    {{ old('platform') === 'android' ? 'checked' : '' }}
                                >
                                <div class="flex items-center gap-3">
                                    <div class="flex h-10 w-10 items-center justify-center rounded-lg bg-emerald-100 text-emerald-700 shrink-0">
                                        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z" />
                                        </svg>
                                    </div>
                                    <div>
                                        <span class="block text-sm font-semibold text-slate-900">Android</span>
                                        <span class="block text-xs text-slate-500">Corporate Mobile Device or Tablet</span>
                                    </div>
                                </div>
                            </label>
                        </div>
                        @error('platform')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <fieldset x-show="targetPlatform === 'android'" :disabled="targetPlatform !== 'android'" x-cloak
                          class="space-y-3 rounded-xl border border-slate-200 p-4">
                    <legend class="px-1 text-sm font-semibold text-slate-900">Android management mode</legend>
                    <label class="flex items-center gap-2 text-sm">
                        <input type="radio" name="management_mode" value="standard" x-model="managementMode">
                        Standard Monitoring
                    </label>
                    <label class="flex items-center gap-2 text-sm">
                        <input type="radio" name="management_mode" value="fully_managed" x-model="managementMode" @disabled($managementOrganizations->isEmpty())>
                        Fully Managed Android (Custom DPC)
                    </label>
                    @if ($managementOrganizations->isEmpty())
                        <p class="text-xs text-slate-600">
                            {{ config('android_management.enabled') ? 'Fully Managed Android requires membership in a management organization.' : 'Fully Managed Android is disabled on this server.' }}
                        </p>
                    @else
                        <div x-show="managementMode === 'fully_managed'">
                            <label for="management_organization" class="block text-sm font-medium text-slate-700">Management organization</label>
                            <select id="management_organization" name="organization_id" :required="targetPlatform === 'android' && managementMode === 'fully_managed'"
                                    :disabled="targetPlatform !== 'android' || managementMode !== 'fully_managed'"
                                    class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                <option value="">Select an organization</option>
                                @foreach ($managementOrganizations as $organization)
                                    <option value="{{ $organization->id }}" @selected(old('organization_id') === $organization->id)>{{ $organization->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                </fieldset>

                <!-- Form Buttons -->
                <div class="flex items-center justify-end gap-3 border-t border-slate-200 pt-6">
                    <a
                        href="{{ route('admin.devices.index') }}"
                        class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 transition"
                    >
                        Cancel
                    </a>
                    <button
                        type="submit"
                        class="rounded-lg bg-indigo-600 px-5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 transition"
                    >
                        <span x-text="targetPlatform === 'android' && managementMode === 'fully_managed' ? 'Provision Fully Managed Device' : 'Generate Enrollment Token'">Generate Enrollment Token</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</x-layouts.admin>
