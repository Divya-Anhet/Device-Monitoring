@if (config('android_management.experience_enabled'))
    @php($base = url('/admin/android-policy/'.$organization))
    @php($permissionRules = $policySettings['runtime_permissions'] ?? [])
    @php($kiosk = $policySettings['kiosk'] ?? ['mode' => 'off', 'packages' => [], 'features' => []])
    <section id="kiosk-application-picker" class="rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="mb-3 text-lg font-semibold">Runtime permissions and kiosk</h2>
        <form method="GET" class="mb-4 flex flex-wrap items-end gap-2">
            @if ($editPolicy)
                <input type="hidden" name="policy" value="{{ $editPolicy->id }}">
            @endif
            <label class="text-sm">Inventory target
                <select name="kiosk_target" class="block rounded border p-2">
                    <option value="">Choose a device or group</option>
                    @foreach ($devices as $target)
                        <option value="device:{{ $target->device_id }}" @selected($kioskDevice === $target->device_id)>{{ $target->device?->name }} · {{ $target->device?->device_uid }}</option>
                    @endforeach
                    @foreach ($policyGroups as $target)
                        <option value="group:{{ $target->id }}" @selected($kioskGroup === (int) $target->id)>Group · {{ $target->name }}</option>
                    @endforeach
                </select>
            </label>
            <button class="rounded border px-3 py-2 text-sm">Load stored inventory</button>
        </form>
        @include('admin.apps.android-inventory-status')
        <form method="POST" action="{{ $base }}/experience" class="space-y-4">
            <input type="hidden" name="kiosk_choices_present" value="1">
            <input type="hidden" name="kiosk_inventory_device" value="{{ $kioskDevice }}">
            <input type="hidden" name="kiosk_inventory_group" value="{{ $kioskGroup }}">
            @csrf
            <div class="grid gap-3 sm:grid-cols-2">
                @if ($editPolicy)
                    <input type="hidden" name="policy_id" value="{{ $editPolicy->id }}">
                    <input type="hidden" name="expected_version" value="{{ $editVersion->version }}">
                @endif
                <label class="text-sm">Policy name <input name="name" class="block w-full rounded border p-2" value="{{ $editPolicy?->name }}" required></label>
            </div>
            <fieldset class="rounded border border-slate-200 p-3">
                <legend class="px-1 text-sm font-semibold">Application permissions</legend>
                <p class="mb-2 text-sm text-slate-600">Grant, deny, or return each selected permission to Android’s default behavior.</p>
                @foreach (range(0, min(39, count($permissionRules) + 3)) as $row)
                    <div class="grid gap-2 py-1 sm:grid-cols-3">
                        <select name="permission_rows[{{ $row }}][package]" class="rounded border p-2" aria-label="Approved application">
                            <option value="">Select application</option>
                            @foreach ($approvedPackages as $app)
                                <option value="{{ $app->package_id }}" @selected(($permissionRules[$row]['package'] ?? null) === $app->package_id)>{{ $app->package_id }}</option>
                            @endforeach
                        </select>
                        <select name="permission_rows[{{ $row }}][permission]" class="rounded border p-2" aria-label="Runtime permission">
                            @foreach (array_keys(\App\Services\AndroidExperienceSettings::PERMISSIONS) as $permission)
                                <option value="{{ $permission }}" @selected(($permissionRules[$row]['permission'] ?? null) === $permission)>{{ ucfirst(strtolower(str_replace('_', ' ', $permission))) }}</option>
                            @endforeach
                        </select>
                        <select name="permission_rows[{{ $row }}][state]" class="rounded border p-2" aria-label="Permission state">
                            @foreach (['default' => 'Default', 'grant' => 'Grant', 'deny' => 'Deny'] as $state => $label)
                                <option value="{{ $state }}" @selected(($permissionRules[$row]['state'] ?? 'default') === $state)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                @endforeach
            </fieldset>
            <fieldset class="grid gap-3 rounded border border-slate-200 p-3 sm:grid-cols-2">
                <legend class="px-1 text-sm font-semibold">Kiosk</legend>
                <label class="text-sm">Mode
                    <select name="mode" class="block w-full rounded border p-2">
                        @foreach (['off' => 'Off', 'single' => 'Single app', 'multi' => 'Multiple apps'] as $mode => $label)
                            <option value="{{ $mode }}" @selected($kiosk['mode'] === $mode)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                @include('admin.apps.android-kiosk-choices')
                <div class="flex flex-wrap gap-3 text-sm sm:col-span-2">
                    @foreach (\App\Services\AndroidExperienceSettings::FEATURES as $feature)
                        <label><input type="checkbox" name="kiosk_features[]" value="{{ $feature }}" @checked(in_array($feature, $kiosk['features'], true))> {{ ucfirst(str_replace('_', ' ', $feature)) }}</label>
                    @endforeach
                </div>
                <p class="text-sm text-slate-600 sm:col-span-2">Android Home stays available for administrator recovery. Issue a recovery code to each device before enabling kiosk.</p>
            </fieldset>
            <button class="rounded-lg border border-indigo-300 px-4 py-2 text-indigo-800">Publish permission and kiosk policy</button>
        </form>
        <div class="mt-5 space-y-3 border-t border-slate-200 pt-4">
            <h3 class="font-semibold">Assignments and recovery</h3>
            @foreach ($policyDevices as $entry)
                @php($assignment = $compliance[$entry->device_id])
                <div class="flex flex-wrap items-end gap-2 border-b border-slate-100 pb-2">
                    <p class="min-w-36 text-sm">{{ $entry->device?->name }}</p>
                    <form method="POST" action="{{ $base }}/devices/{{ $entry->device_id }}/assignment" class="flex flex-wrap gap-2">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="catalog_form" value="1">
                        <select name="policy_id" class="rounded border p-2 text-sm" aria-label="Direct device policy">
                            <option value="">Use group policy</option>
                            @foreach ($policies as $policy)
                                <option value="{{ $policy->id }}" @selected((int) $assignment['direct_policy_id'] === (int) $policy->id)>{{ $policy->name }}</option>
                            @endforeach
                        </select>
                        <select name="group_id" class="rounded border p-2 text-sm" aria-label="Device group">
                            <option value="">No group</option>
                            @foreach ($policyGroups as $group)
                                <option value="{{ $group->id }}" @selected((int) $assignment['group_id'] === (int) $group->id)>{{ $group->name }}</option>
                            @endforeach
                        </select>
                        <button class="rounded border border-indigo-300 px-3 py-2 text-sm text-indigo-800">Assign device</button>
                    </form>
                    <form method="POST" action="{{ $base }}/devices/{{ $entry->device_id }}/kiosk-recovery" target="_blank">
                        @csrf
                        <button class="rounded border px-3 py-2 text-sm">Issue recovery code</button>
                    </form>
                    @if ($assignment['kiosk_enforcement']['desired_mode'] !== 'off')
                    <form method="POST" action="{{ $base }}/devices/{{ $entry->device_id }}/kiosk-deactivate">
                        @csrf
                        <button class="rounded border px-3 py-2 text-sm">Deactivate kiosk</button>
                    </form>
                    @endif
                    @if ($assignment['status'] === 'noncompliant')
                        <form method="POST" action="{{ $base }}/devices/{{ $entry->device_id }}/retry">
                            @csrf
                            <button class="rounded border px-3 py-2 text-sm">Retry policy synchronization</button>
                        </form>
                    @endif
                </div>
            @endforeach
            {{ $policyDevices->links() }}
            <form method="POST" action="{{ $base }}/groups" class="flex items-end gap-2">
                @csrf
                <label class="text-sm">New group name <input name="name" class="block rounded border p-2" maxlength="120" required></label>
                <button class="rounded border px-3 py-2 text-sm">Create group</button>
            </form>
            @foreach ($policyGroups as $group)
                <form method="POST" action="{{ $base }}/groups/{{ $group->id }}/assignment" class="flex flex-wrap items-center gap-2">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="catalog_form" value="1">
                    <span class="min-w-36 text-sm">{{ $group->name }}</span>
                    <select name="policy_id" class="rounded border p-2 text-sm" aria-label="Group policy">
                        <option value="">Clear group policy</option>
                        @foreach ($policies as $policy)
                            <option value="{{ $policy->id }}" @selected((int) $group->policy_id === (int) $policy->id)>{{ $policy->name }}</option>
                        @endforeach
                    </select>
                    <button class="rounded border border-indigo-300 px-3 py-2 text-sm text-indigo-800">Assign group</button>
                </form>
            @endforeach
        </div>
        <div class="mt-4 space-y-1">
            @foreach ($compliance as $entry)
                <p class="text-sm">{{ $entry['device_uid'] }} · {{ ucfirst(str_replace('_', ' ', $entry['status'])) }}
                    @if ($entry['kiosk_enforcement']['mode'])
                        · Kiosk {{ ucfirst($entry['kiosk_enforcement']['mode']) }}
                    @endif
                    · Enforcement: {{ ucfirst(str_replace('_', ' ', $entry['kiosk_enforcement']['status'])) }}
                    @if (($entry['capabilities']['usb_data_signaling'] ?? null) === false)
                        · <span class="text-amber-800">USB data restriction: Unsupported by hardware</span>
                    @endif
                    @if ($entry['rollback_status'])
                        · Rollback: {{ $entry['rollback_status'] }}
                    @endif
                    @if (! empty($entry['kiosk_lease']))
                        · Lease: {{ ucfirst(str_replace('_', ' ', $entry['kiosk_lease']['status'])) }}
                        @if ($entry['kiosk_lease']['lease_expires_at'])
                            (expires {{ \App\Support\DashboardTime::format($entry['kiosk_lease']['lease_expires_at']) }})
                        @endif
                    @endif
                    @foreach ($entry['last_result']['errors'] ?? [] as $error)
                        <span class="block text-red-700">{{ str_replace([':', '_'], [' · ', ' '], $error) }}</span>
                    @endforeach
                </p>
            @endforeach
            <a href="{{ route('admin.reports.android-compliance', ['organization_id' => $organization]) }}" class="text-sm text-indigo-700">Full permission and kiosk compliance</a>
        </div>
    </section>
@endif

