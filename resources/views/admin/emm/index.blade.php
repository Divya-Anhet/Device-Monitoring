<x-layouts.admin title="Android EMM" headerTitle="Android EMM (Fully Managed / Device Owner)">
    <div class="space-y-6">
        @if (session('status'))
            <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('status') }}</div>
        @endif
        @if (session('error'))
            <div class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{{ session('error') }}</div>
        @endif

        <!-- Provider Status & Capabilities -->
        <section class="rounded-xl border border-slate-200 bg-white p-5 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h2 class="text-base font-bold text-slate-900">EMM Provider: {{ ucfirst($providerName) }}</h2>
                    <p class="text-xs text-slate-600 mt-1">
                        Integration: <span class="font-semibold {{ $emmEnabled ? 'text-emerald-700' : 'text-amber-700' }}">{{ $emmEnabled ? 'Enabled' : 'Disabled (EMM_ENABLED=false)' }}</span>
                        &middot;
                        Credentials: <span class="font-semibold {{ $providerConfigured ? 'text-emerald-700' : 'text-amber-700' }}">{{ $providerConfigured ? 'Configured' : 'Not Configured' }}</span>
                        &middot;
                        Wipe: <span class="font-semibold {{ $emmWipeEnabled ? 'text-rose-700' : 'text-slate-600' }}">{{ $emmWipeEnabled ? 'Enabled' : 'Disabled (EMM_WIPE_ENABLED=false)' }}</span>
                    </p>
                </div>
                <form method="POST" action="{{ route('admin.emm.devices.sync') }}">
                    @csrf
                    <button type="submit" class="rounded-lg bg-indigo-600 px-3.5 py-2 text-sm font-semibold text-white hover:bg-indigo-500">
                        Sync EMM Devices
                    </button>
                </form>
            </div>

            <div class="grid gap-2 sm:grid-cols-3 text-xs">
                @foreach ($capabilities as $feature => $meta)
                    <div class="rounded-lg border border-slate-200 bg-slate-50 p-2.5">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-semibold text-slate-800">{{ str_replace('_', ' ', ucfirst($feature)) }}</span>
                            <span class="rounded-full px-2 py-0.5 font-medium {{ $meta['supported'] ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-800' }}">
                                {{ $meta['status'] }}
                            </span>
                        </div>
                        <p class="mt-1 text-slate-500 break-words">{{ $meta['note'] }}</p>
                    </div>
                @endforeach
            </div>
        </section>

        <!-- Managed EMM Devices -->
        <section class="rounded-xl border border-slate-200 bg-white overflow-hidden">
            <div class="border-b border-slate-200 px-5 py-3 flex items-center justify-between">
                <h2 class="text-base font-bold text-slate-900">EMM Managed Devices ({{ $emmDevices->count() }})</h2>
                <span class="text-xs text-slate-500">Separate from basic Android Agent enrollment</span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-slate-600">
                        <tr>
                            <th class="px-4 py-3">Device</th>
                            <th class="px-4 py-3">External ID</th>
                            <th class="px-4 py-3">Linked Agent Record</th>
                            <th class="px-4 py-3">Mode / Status</th>
                            <th class="px-4 py-3">Compliance</th>
                            <th class="px-4 py-3">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($emmDevices as $ed)
                            @php($latestAssign = $ed->assignments->sortByDesc('id')->first())
                            <tr>
                                <td class="px-4 py-3">
                                    <div class="font-semibold text-slate-900">{{ $ed->device_name ?? 'Unnamed EMM Device' }}</div>
                                    <div class="text-xs text-slate-500">{{ $ed->model ?? '—' }} &middot; Android {{ $ed->os_version ?? '—' }}</div>
                                </td>
                                <td class="px-4 py-3 font-mono text-xs">{{ $ed->external_device_id }}</td>
                                <td class="px-4 py-3">
                                    <form method="POST" action="{{ route('admin.emm.devices.link', $ed) }}" class="flex items-center gap-2">
                                        @csrf
                                        @method('PATCH')
                                        <select name="device_id" class="rounded border border-slate-300 px-2 py-1 text-xs">
                                            <option value="">Unlinked</option>
                                            @foreach ($basicAndroidDevices as $bd)
                                                <option value="{{ $bd->id }}" @selected($ed->device_id === $bd->id)>{{ $bd->name }} ({{ $bd->device_uid }})</option>
                                            @endforeach
                                        </select>
                                        <button class="rounded border border-slate-300 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50">Save</button>
                                    </form>
                                </td>
                                <td class="px-4 py-3 text-xs">
                                    <span class="font-medium">{{ $ed->enrollment_mode }}</span> / <span>{{ $ed->status }}</span>
                                </td>
                                <td class="px-4 py-3 text-xs">
                                    @if ($latestAssign)
                                        <span class="rounded-full px-2 py-0.5 font-semibold {{ $latestAssign->compliance_status === 'applied' ? 'bg-emerald-50 text-emerald-700' : ($latestAssign->compliance_status === 'failed' ? 'bg-rose-50 text-rose-700' : 'bg-amber-50 text-amber-800') }}">
                                            {{ ucfirst($latestAssign->compliance_status) }}
                                        </span>
                                        <div class="text-slate-500 mt-0.5">{{ $latestAssign->last_synced_at?->diffForHumans() ?? 'Never' }}</div>
                                    @else
                                        <span class="text-slate-400">No policy assigned</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    <a href="{{ route('admin.emm.devices.show', $ed) }}" class="text-xs font-semibold text-indigo-700 hover:underline">Manage &amp; Compliance</a>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-6 text-slate-500">No EMM devices synced yet. Configure provider credentials and click Sync EMM Devices.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <!-- Custom EMM Policy Builder -->
        <section class="rounded-xl border border-slate-200 bg-white p-5 space-y-4">
            <h2 class="text-base font-bold text-slate-900">Create Custom EMM Policy</h2>
            <form method="POST" action="{{ route('admin.emm.policies.store') }}" class="grid gap-4 sm:grid-cols-2">
                @csrf
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">Policy Name</label>
                    <input type="text" name="name" required placeholder="Honor Pad 9 Warehouse Policy" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">Description</label>
                    <input type="text" name="description" placeholder="Fully Managed restrictions and kiosk settings" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </div>

                <div class="rounded-lg border border-slate-200 p-3 space-y-2">
                    <div class="text-xs font-bold text-slate-800">Passcode Rules</div>
                    <div class="grid grid-cols-2 gap-2 text-xs">
                        <div>
                            <label class="block text-slate-600">Min Length</label>
                            <input type="number" name="passcode_min_length" min="4" max="16" value="6" class="w-full rounded border border-slate-300 px-2 py-1">
                        </div>
                        <div>
                            <label class="block text-slate-600">Auto-lock (min)</label>
                            <input type="number" name="passcode_auto_lock_minutes" min="1" max="60" value="5" class="w-full rounded border border-slate-300 px-2 py-1">
                        </div>
                    </div>
                    <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                        <input type="checkbox" name="passcode_require_alphanumeric" value="1"> Require alphanumeric passcode
                    </label>
                </div>

                <div class="rounded-lg border border-slate-200 p-3 space-y-2">
                    <div class="text-xs font-bold text-slate-800">Device Restrictions</div>
                    <div class="space-y-1 text-xs text-slate-700">
                        <label class="flex items-center gap-2"><input type="checkbox" name="disable_camera" value="1"> Disable Camera</label>
                        <label class="flex items-center gap-2"><input type="checkbox" name="disable_microphone" value="1"> Disable Microphone</label>
                        <label class="flex items-center gap-2"><input type="checkbox" name="allow_unknown_sources" value="1"> Allow Unknown App Installs</label>
                    </div>
                </div>

                <div class="rounded-lg border border-amber-200 bg-amber-50/40 p-3 space-y-2">
                    <div class="text-xs font-bold text-slate-800">Per-App Permissions <span class="text-amber-800">(Unconfirmed in API — marked Unsupported if changed)</span></div>
                    <div class="grid grid-cols-3 gap-2 text-xs">
                        <div>
                            <label class="block text-slate-600">Camera</label>
                            <select name="camera_permission_policy" class="w-full rounded border border-slate-300 px-2 py-1">
                                <option value="user_controlled">User controlled</option>
                                <option value="allow">Allow</option>
                                <option value="deny">Deny</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-slate-600">Microphone</label>
                            <select name="mic_permission_policy" class="w-full rounded border border-slate-300 px-2 py-1">
                                <option value="user_controlled">User controlled</option>
                                <option value="allow">Allow</option>
                                <option value="deny">Deny</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-slate-600">Location</label>
                            <select name="location_permission_policy" class="w-full rounded border border-slate-300 px-2 py-1">
                                <option value="user_controlled">User controlled</option>
                                <option value="allow">Allow</option>
                                <option value="deny">Deny</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="rounded-lg border border-slate-200 p-3 space-y-2">
                    <div class="text-xs font-bold text-slate-800">Kiosk Mode</div>
                    <div class="grid grid-cols-2 gap-2 text-xs">
                        <div>
                            <label class="block text-slate-600">Mode</label>
                            <select name="kiosk_mode" class="w-full rounded border border-slate-300 px-2 py-1">
                                <option value="none">Disabled</option>
                                <option value="single">Single App Kiosk</option>
                                <option value="multi">Multi App Kiosk</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-slate-600">Admin Exit Passcode</label>
                            <input type="text" name="kiosk_exit_passcode" placeholder="Optional 4-16 chars" class="w-full rounded border border-slate-300 px-2 py-1">
                        </div>
                    </div>
                    <div class="text-xs">
                        <label class="block text-slate-600">Allowed Packages (comma-separated)</label>
                        <input type="text" name="kiosk_allowed_packages" placeholder="com.company.deviceagent,com.example.scanner" class="w-full rounded border border-slate-300 px-2 py-1">
                    </div>
                </div>

                <div class="sm:col-span-2">
                    <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800">Save Policy</button>
                </div>
            </form>
        </section>

        <!-- Existing Policies & Assignment -->
        <section class="rounded-xl border border-slate-200 bg-white overflow-hidden">
            <div class="border-b border-slate-200 px-5 py-3">
                <h2 class="text-base font-bold text-slate-900">EMM Policies ({{ $policies->count() }})</h2>
            </div>
            <div class="divide-y divide-slate-100">
                @forelse ($policies as $policy)
                    @php($latestVersion = $policy->versions->first())
                    <div class="p-4 flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <div class="font-semibold text-slate-900">{{ $policy->name }} <span class="text-xs font-mono text-slate-500">v{{ $policy->current_version }}</span></div>
                            <div class="text-xs text-slate-600">{{ $policy->description ?? 'No description' }}</div>
                            @if (! empty($latestVersion?->unsupported_features))
                                <div class="mt-1 text-xs text-amber-800">Unconfirmed/Unsupported: {{ implode(', ', $latestVersion->unsupported_features) }}</div>
                            @endif
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            <form method="POST" action="{{ route('admin.emm.policies.assign', $policy) }}" class="flex items-center gap-2">
                                @csrf
                                <input type="hidden" name="target_type" value="device">
                                <select name="emm_device_id" required class="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs">
                                    <option value="">Select EMM device...</option>
                                    @foreach ($emmDevices as $ed)
                                        <option value="{{ $ed->id }}">{{ $ed->device_name ?? $ed->external_device_id }}</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-500">Assign Device</button>
                            </form>

                            <form method="POST" action="{{ route('admin.emm.policies.assign', $policy) }}" class="flex items-center gap-2">
                                @csrf
                                <input type="hidden" name="target_type" value="group">
                                <input type="text" name="external_group_id" required placeholder="Group ID" class="w-24 rounded-lg border border-slate-300 px-2 py-1.5 text-xs">
                                <input type="text" name="group_name" placeholder="Group name" class="w-28 rounded-lg border border-slate-300 px-2 py-1.5 text-xs">
                                <button type="submit" class="rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-100">Assign Group</button>
                            </form>
                        </div>
                    </div>
                    <details class="px-4 pb-3 text-xs">
                        <summary class="cursor-pointer font-semibold text-slate-600 hover:text-slate-900">Edit / Publish New Version</summary>
                        <form method="POST" action="{{ route('admin.emm.policies.update', $policy) }}" class="mt-2 grid gap-2 sm:grid-cols-4 rounded-lg border border-slate-200 bg-slate-50 p-3">
                            @csrf
                            @method('PATCH')
                            <input type="text" name="name" value="{{ $policy->name }}" required class="rounded border border-slate-300 px-2 py-1">
                            <input type="text" name="description" value="{{ $policy->description }}" placeholder="Description" class="rounded border border-slate-300 px-2 py-1">
                            <input type="number" name="passcode_min_length" value="{{ $latestVersion?->settings['passcode']['min_length'] ?? 6 }}" min="4" max="16" class="rounded border border-slate-300 px-2 py-1" placeholder="Min passcode">
                            <button type="submit" class="rounded bg-slate-900 px-3 py-1 font-semibold text-white">Save as v{{ $policy->current_version + 1 }}</button>
                        </form>
                    </details>
                @empty
                    <div class="p-4 text-sm text-slate-500">No EMM policies created yet.</div>
                @endforelse
            </div>
        </section>
    </div>
</x-layouts.admin>
