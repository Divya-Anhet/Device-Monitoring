<x-layouts.admin :title="'Edit Employee ' . $employee->employee_id . ' - ' . config('app.name')" headerTitle="Edit Employee">
    <div class="max-w-4xl mx-auto space-y-6">
        <!-- Back Navigation -->
        <div>
            <a href="{{ route('admin.employees.show', $employee) }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-slate-800 transition">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18" />
                </svg>
                Back to Employee Details
            </a>
        </div>

        <!-- Form Card -->
        <div class="rounded-xl bg-white shadow-xs border border-slate-200 overflow-hidden">
            <div class="border-b border-slate-200 px-6 py-5 flex items-center justify-between">
                <div>
                    <h1 class="text-xl font-bold tracking-tight text-slate-900">Edit Employee Details</h1>
                    <p class="mt-1 text-xs text-slate-500">Update employee records and department designation.</p>
                </div>
                <span class="font-mono text-xs px-2.5 py-1 rounded-md bg-slate-100 text-slate-700 font-semibold">
                    {{ $employee->employee_id }}
                </span>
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

            <form action="{{ route('admin.employees.update', $employee) }}" method="POST" class="p-6 space-y-6">
                @csrf
                @method('PUT')

                <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                    <!-- Employee ID -->
                    <div>
                        <label for="employee_id" class="block text-sm font-medium text-slate-700">
                            Employee ID <span class="text-rose-500">*</span>
                        </label>
                        <div class="mt-1.5">
                            <input
                                type="text"
                                id="employee_id"
                                name="employee_id"
                                value="{{ old('employee_id', $employee->employee_id) }}"
                                required
                                class="block w-full rounded-lg border-0 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 placeholder:text-slate-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600 font-mono"
                            >
                        </div>
                        @error('employee_id')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Full Name -->
                    <div>
                        <label for="name" class="block text-sm font-medium text-slate-700">
                            Full Name <span class="text-rose-500">*</span>
                        </label>
                        <div class="mt-1.5">
                            <input
                                type="text"
                                id="name"
                                name="name"
                                value="{{ old('name', $employee->name) }}"
                                required
                                class="block w-full rounded-lg border-0 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 placeholder:text-slate-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                            >
                        </div>
                        @error('name')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Email Address -->
                    <div>
                        <label for="email" class="block text-sm font-medium text-slate-700">
                            Email Address <span class="text-rose-500">*</span>
                        </label>
                        <div class="mt-1.5">
                            <input
                                type="email"
                                id="email"
                                name="email"
                                value="{{ old('email', $employee->email) }}"
                                required
                                class="block w-full rounded-lg border-0 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 placeholder:text-slate-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                            >
                        </div>
                        @error('email')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Contact Number -->
                    <div>
                        <label for="contact_number" class="block text-sm font-medium text-slate-700">
                            Contact Number
                        </label>
                        <div class="mt-1.5">
                            <input
                                type="text"
                                id="contact_number"
                                name="contact_number"
                                value="{{ old('contact_number', $employee->contact_number) }}"
                                placeholder="e.g. +1 (555) 019-2834"
                                class="block w-full rounded-lg border-0 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 placeholder:text-slate-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                            >
                        </div>
                        @error('contact_number')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Department -->
                    <div>
                        <label for="department" class="block text-sm font-medium text-slate-700">
                            Department <span class="text-rose-500">*</span>
                        </label>
                        <div class="mt-1.5">
                            <input
                                type="text"
                                id="department"
                                name="department"
                                value="{{ old('department', $employee->department) }}"
                                required
                                class="block w-full rounded-lg border-0 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 placeholder:text-slate-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                            >
                        </div>
                        @error('department')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Designation -->
                    <div>
                        <label for="designation" class="block text-sm font-medium text-slate-700">
                            Designation <span class="text-rose-500">*</span>
                        </label>
                        <div class="mt-1.5">
                            <input
                                type="text"
                                id="designation"
                                name="designation"
                                value="{{ old('designation', $employee->designation) }}"
                                required
                                class="block w-full rounded-lg border-0 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 placeholder:text-slate-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                            >
                        </div>
                        @error('designation')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Joining Date -->
                    <div>
                        <label for="joining_date" class="block text-sm font-medium text-slate-700">
                            Joining Date <span class="text-rose-500">*</span>
                        </label>
                        <div class="mt-1.5">
                            <input
                                type="date"
                                id="joining_date"
                                name="joining_date"
                                value="{{ old('joining_date', $employee->joining_date ? $employee->joining_date->format('Y-m-d') : '') }}"
                                required
                                class="block w-full rounded-lg border-0 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                            >
                        </div>
                        @error('joining_date')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Employee Status -->
                    <div>
                        <label for="status" class="block text-sm font-medium text-slate-700">
                            Employee Status <span class="text-rose-500">*</span>
                        </label>
                        <div class="mt-1.5">
                            <select
                                id="status"
                                name="status"
                                required
                                class="block w-full rounded-lg border-0 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                            >
                                <option value="active" {{ old('status', $employee->status) === 'active' ? 'selected' : '' }}>Active</option>
                                <option value="inactive" {{ old('status', $employee->status) === 'inactive' ? 'selected' : '' }}>Inactive</option>
                            </select>
                        </div>
                        @error('status')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <!-- Form Buttons -->
                <div class="flex items-center justify-end gap-3 border-t border-slate-200 pt-6">
                    <a
                        href="{{ route('admin.employees.show', $employee) }}"
                        class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 transition"
                    >
                        Cancel
                    </a>
                    <button
                        type="submit"
                        class="rounded-lg bg-indigo-600 px-5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 transition"
                    >
                        Save Changes
                    </button>
                </div>
            </form>
        </div>
    </div>
</x-layouts.admin>
