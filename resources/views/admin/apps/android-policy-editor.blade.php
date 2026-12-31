<section class="rounded-xl border border-slate-200 bg-white p-5">
    @php($policyUrl = url('/admin/android-policy/'.$organization.'/policies'))
    <h2 class="mb-3 text-lg font-semibold">Security policy</h2>
    <form method="GET" action="{{ route('admin.android-apps.index', $organization) }}" class="mb-4 flex items-end gap-2">
        <label class="text-sm">Policy
            <select name="policy" class="block rounded border p-2">
                <option value="">Create a policy</option>
                @foreach ($policies as $policy)
                    <option value="{{ $policy->id }}" @selected($editPolicy?->id === $policy->id)>{{ $policy->name }}</option>
                @endforeach
            </select>
        </label>
        <button class="rounded border px-3 py-2 text-sm">Load policy</button>
    </form>
    @if ($editPolicy)
        <p class="mb-3 text-sm">Editing version {{ $editVersion->version }}.
            <a class="text-indigo-700 underline" href="{{ route('admin.android-apps.index', [$organization, 'policy' => $editPolicy->id]) }}">Reload latest version</a>
        </p>
    @endif
    <form method="POST" action="{{ $policyUrl.($editPolicy ? '/'.$editPolicy->id : '') }}" class="grid gap-3 sm:grid-cols-2">
        @csrf
        @if ($editPolicy)
            @method('PUT')
            <input type="hidden" name="expected_version" value="{{ $editVersion->version }}">
        @endif
        <input type="hidden" name="catalog_form" value="1">
        <label class="text-sm">Policy name <input class="block w-full rounded border p-2" name="name" value="{{ $editPolicy?->name }}" required></label>
        @foreach ([
            'disable_camera' => 'Disable camera', 'block_unknown_sources' => 'Block unknown sources',
            'disable_screen_capture' => 'Disable screen capture', 'disable_usb_data' => 'Disable USB data',
            'restrict_bluetooth_config' => 'Restrict Bluetooth configuration', 'restrict_wifi_config' => 'Restrict Wi-Fi configuration',
            'restrict_app_install' => 'Restrict app installation', 'restrict_app_uninstall' => 'Restrict app uninstallation',
        ] as $key => $label)
            <label class="text-sm">{{ $label }}
                <select class="block rounded border p-2" name="settings[{{ $key }}]">
                    <option value="0" @selected(! ($policySettings[$key] ?? false))>Off</option>
                    <option value="1" @selected($policySettings[$key] ?? false)>On</option>
                </select>
                @if ($key === 'disable_usb_data')
                    <span class="mt-1 block text-xs text-slate-600">Requires device hardware/HAL support. Unsupported devices report noncompliant rather than enforced.</span>
                @endif
            </label>
        @endforeach
        @foreach ([
            'password_complexity' => ['Password complexity', [0 => 'System default', 65536 => 'Low', 196608 => 'Medium']],
            'max_screen_lock_seconds' => ['Maximum time before screen lock', [0 => 'System default', 30 => '30 seconds', 60 => '1 minute', 300 => '5 minutes', 900 => '15 minutes', 1800 => '30 minutes']],
            'app_mode' => ['Managed app list', ['none' => 'Off', 'allowlist' => 'Catalog allowlist', 'strict_allowlist' => 'Strict allowlist for eligible installed apps', 'blocklist' => 'Blocklist']],
        ] as $key => [$label, $options])
            <label class="text-sm">{{ $label }}
                <select class="block rounded border p-2" name="settings[{{ $key }}]">
                    @foreach ($options as $value => $option)
                        <option value="{{ $value }}" @selected(($policySettings[$key] ?? array_key_first($options)) === $value)>{{ $option }}</option>
                    @endforeach
                </select>
            </label>
        @endforeach
        <label class="text-sm">Packages for this list
            <select class="block w-full rounded border p-2" name="settings[app_packages][]" multiple>
                @foreach ($approvedPackages as $app)
                    <option value="{{ $app->package_id }}" @selected(in_array($app->package_id, $policySettings['app_packages'] ?? [], true) && ! isset($policySettings['app_inventory'][$app->package_id]))>{{ $app->package_id }}</option>
                @endforeach
            </select>
        </label>
        @if ($kioskTargets->isNotEmpty())
            <input type="hidden" name="app_inventory_choices_present" value="1">
            <input type="hidden" name="app_inventory_device" value="{{ $kioskDevice }}">
            <input type="hidden" name="app_inventory_group" value="{{ $kioskGroup }}">
            <label class="text-sm">Installed apps for this list
                <select class="block w-full rounded border p-2" name="app_inventory_packages[]" multiple>
                    @foreach ($kioskInventory as $package => $rows)
                        @if ($kioskTargets->every(fn ($device) => \App\Services\AndroidKioskApplications::reason($device, $rows->firstWhere('device_id', $device->device_id)) === null))
                            <option value="{{ $package }}" @selected(isset($policySettings['app_inventory'][$package]))>{{ $rows->first()->name }} · {{ $package }}</option>
                        @endif
                    @endforeach
                </select>
            </label>
        @else
            @foreach (array_keys($policySettings['app_inventory'] ?? []) as $selected)
                <input type="hidden" name="settings[app_packages][]" value="{{ $selected }}">
            @endforeach
            <p class="text-sm text-slate-600">Load a device or group with the inventory selector below to add installed applications.</p>
        @endif
        <button class="self-end justify-self-start rounded border border-indigo-300 px-4 py-2 text-indigo-800">Publish policy</button>
    </form>
</section>
@if ($editPolicy)
    <section class="rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="mb-3 text-lg font-semibold">Policy version history</h2>
        <p class="mb-3 text-sm text-slate-600">Restoring a version publishes a new version. Device assignments remain in place.</p>
        @foreach ($versions as $version)
            <div class="flex flex-wrap items-center justify-between gap-2 border-t py-2 text-sm">
                <span>Version {{ $version->version }} · {{ \App\Support\DashboardTime::format($version->created_at) }}
                    @if ($version->restored_from_version) · Restored from {{ $version->restored_from_version }} @endif
                </span>
                @if ($version->version !== $editVersion->version)
                    <form method="POST" action="{{ $policyUrl.'/'.$editPolicy->id.'/rollback' }}">
                        @csrf
                        <input type="hidden" name="expected_version" value="{{ $editVersion->version }}">
                        <input type="hidden" name="version" value="{{ $version->version }}">
                        <input type="hidden" name="catalog_form" value="1">
                        <button class="rounded border px-3 py-1">Restore version {{ $version->version }}</button>
                    </form>
                @endif
            </div>
        @endforeach
        {{ $versions->links() }}
    </section>
@endif
