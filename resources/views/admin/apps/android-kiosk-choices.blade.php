@php
    $packageNames = $kioskInventory->keys()->merge($kioskCatalog->keys())->merge($kiosk['packages'])->unique()->sort();
    $selectedInstalled = collect($kiosk['selection'] ?? [])->filter(fn ($entry) => $entry['source'] === 'installed')->keys();
@endphp
<div class="space-y-3 sm:col-span-2" data-kiosk-choices>
    <div class="flex flex-wrap items-end gap-3">
        <label class="text-sm">Find applications
            <input type="search" data-kiosk-search class="block rounded border p-2" placeholder="Name or package">
        </label>
        <label class="text-sm">Filter applications
            <select data-kiosk-filter class="block rounded border p-2">
                <option value="">All sources</option>
                <option value="installed">Installed inventory</option>
                <option value="catalog">Approved APK catalog</option>
                <option value="eligible">Eligible installed apps</option>
            </select>
        </label>
    </div>
    <p class="text-sm text-slate-600">Selecting an installed application authorizes its observed identity for this kiosk policy. Catalog applications use the separate APK deployment controls.</p>
    @if (($kioskDevice || $kioskGroup) && $kioskTargets->isEmpty())
        <p class="text-sm text-amber-800">The selected group has no device members.</p>
    @endif
    <div class="max-h-96 overflow-auto rounded border">
        <table class="w-full text-left text-sm">
            <thead class="sticky top-0 bg-slate-100">
                <tr><th class="p-2">Application</th><th class="p-2">Installed inventory</th><th class="p-2">Approved APK catalog</th><th class="p-2">Kiosk selection</th></tr>
            </thead>
            <tbody>
            @forelse ($packageNames as $package)
                @php
                    $inventory = $kioskInventory->get($package, collect());
                    $sample = $inventory->first();
                    $catalog = $kioskCatalog->get($package);
                    $availability = $kioskTargets->mapWithKeys(function ($device) use ($inventory) {
                        $matches = $inventory->where('device_id', $device->device_id);
                        return [$device->device_id => \App\Services\AndroidKioskApplications::reason($device,
                            $matches->count() === 1 ? $matches->first() : null)];
                    });
                    $signers = $inventory->map(fn ($app) => $app->kiosk_identity['signer'] ?? null)->filter()->unique();
                    $eligible = $availability->isNotEmpty() && $availability->every(fn ($reason) => $reason === null)
                        && $signers->count() === 1;
                    $selected = in_array($package, old('kiosk_packages', $kiosk['packages']), true) ||
                        in_array($package, old('kiosk_installed', []), true);
                    $wasInstalled = $selectedInstalled->contains($package) || in_array($package, old('kiosk_installed', []), true);
                    $name = $sample?->name ?? $catalog?->name ?? $package;
                    $job = $commands->getCollection()->first(fn ($command) => $catalog &&
                        ($command->payload['app_id'] ?? null) === $catalog->id &&
                        ($command->payload['action'] ?? null) === 'install' &&
                        $kioskTargets->contains('device_id', $command->device_id));
                @endphp
                <tr class="border-t"
                    data-kiosk-row data-search="{{ strtolower($name.' '.$package) }}"
                    data-installed="{{ (int) $inventory->isNotEmpty() }}" data-catalog="{{ (int) (bool) $catalog }}"
                    data-eligible="{{ (int) $eligible }}">
                    <td class="p-2 font-medium">{{ $name }}<span class="block break-all font-normal text-slate-600">{{ $package }}</span></td>
                    <td class="p-2">
                        @if ($availability->isNotEmpty())
                            <div>{{ $inventory->pluck('device_id')->unique()->count() }}/{{ $kioskTargets->count() }} installed · {{ $availability->filter(fn ($reason) => $reason === null)->count() }} eligible</div>
                            @if ($sample)
                                <div>{{ $inventory->pluck('version')->filter()->unique()->implode(', ') ?: ($sample->version_code ?? 'Version unavailable') }}
                                    · {{ ($sample->kiosk_identity['system'] ?? false) ? 'System app' : 'User app' }}</div>
                                @if ($signers->count() > 1)
                                    <div class="text-amber-800">Signing identities differ across these devices.</div>
                                @elseif ($signers->count() === 1)
                                    <details><summary>Signing certificate SHA-256</summary><code class="break-all">{{ $signers->first() }}</code></details>
                                @endif
                                <div class="text-slate-600">Last inventory {{ $inventory->max('updated_at') }}</div>
                            @endif
                            @if ($availability->filter()->isNotEmpty())
                                <details><summary>Availability by device</summary>
                                    @foreach ($kioskTargets as $device)
                                        @if ($reason = $availability->get($device->device_id))
                                            <div>{{ $device->device?->name ?? '#'.$device->device_id }} · {{ str_replace('_', ' ', $reason) }}</div>
                                        @endif
                                    @endforeach
                                </details>
                            @endif
                        @else
                            <span class="text-slate-600">Choose an inventory target</span>
                        @endif
                    </td>
                    <td class="p-2">
                        @if ($catalog)
                            {{ $catalog->version ?: 'Version code '.$catalog->version_code }}
                            @if ($job)
                                <span class="block">Deployment {{ $job->status }}</span>
                            @endif
                        @else
                            <span class="text-slate-500">—</span>
                        @endif
                    </td>
                    <td class="p-2">
                        @if ($catalog && ($eligible || $wasInstalled))
                            <select name="kiosk_mixed[{{ $package }}]" aria-label="Kiosk source for {{ $name }}" class="rounded border p-1">
                                <option value="">None</option>
                                <option value="installed" @selected($selected && $wasInstalled)>Installed inventory</option>
                                <option value="catalog" @selected($selected && ! $wasInstalled)>Approved catalog</option>
                            </select>
                        @elseif ($eligible || $wasInstalled)
                            <label><input type="checkbox" name="kiosk_installed[]" value="{{ $package }}" @checked($selected)> Installed inventory</label>
                        @elseif ($catalog)
                            <label><input type="checkbox" name="kiosk_packages[]" value="{{ $package }}" @checked($selected)> Approved catalog</label>
                        @else
                            <span class="text-slate-500">Unavailable</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td class="p-3" colspan="4">No applications to select.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<script>
    document.querySelectorAll('[data-kiosk-choices]').forEach(section => {
        const search = section.querySelector('[data-kiosk-search]');
        const source = section.querySelector('[data-kiosk-filter]');
        function filterKioskApps() {
            for (const row of section.querySelectorAll('[data-kiosk-row]')) {
                row.hidden = !row.dataset.search.includes(search.value.trim().toLowerCase()) ||
                    (source.value !== '' && row.dataset[source.value] !== '1');
            }
        }
        search.addEventListener('input', filterKioskApps);
        source.addEventListener('change', filterKioskApps);
    });
</script>
