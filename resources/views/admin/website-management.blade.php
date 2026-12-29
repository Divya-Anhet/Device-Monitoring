<x-layouts.admin title="Website Management" headerTitle="Website Management">
    <div class="mx-auto max-w-6xl space-y-6">
        @if ($errors->any())
            <div role="alert" class="rounded-lg border border-red-200 bg-red-50 p-4 text-red-800">{{ $errors->first() }}</div>
        @endif
        <form class="flex gap-3" method="GET" action="{{ route('admin.website-management.index') }}">
            <label for="website-organization">Organization</label>
            <select id="website-organization" name="organization" class="rounded border-slate-300">
                @foreach ($organizations as $item)
                    <option value="{{ $item->id }}" @selected($organization === $item->id)>{{ $item->name }}</option>
                @endforeach
            </select>
            <button class="rounded bg-indigo-700 px-3 py-1 text-white">Open</button>
        </form>
        @if ($organization)
            <section class="space-y-4 rounded-xl border bg-white p-5">
                <h2 class="text-lg font-semibold">Policies</h2>
                <p class="text-sm text-slate-600">Enter one HTTPS rule per line. Use *.example.com for a domain and its subdomains, or add a literal path for Android. Windows agents reject exact-path policies.</p>
                @foreach ($policies->concat([null]) as $policy)
                    @php($current = $policy ? $versions[$policy->id]->first() : null)
                    <form class="grid gap-3 rounded-lg border p-4" action="{{ route('admin.website-management.publish', $organization) }}" method="POST">
                        @csrf
                        <input type="hidden" name="policy_id" value="{{ $policy?->id }}">
                        <input type="hidden" name="version" value="{{ $policy?->version ?? 0 }}">
                        <div class="flex flex-wrap gap-3">
                            <label>Policy name <input class="rounded border-slate-300" name="name" value="{{ $policy?->name }}" required maxlength="120"></label>
                            <label>Mode <select class="rounded border-slate-300" name="mode">
                                @foreach (['unrestricted' => 'Unrestricted', 'allowlist' => 'Allowlist', 'blocklist' => 'Blocklist'] as $mode => $label)
                                    <option value="{{ $mode }}" @selected($current?->mode === $mode)>{{ $label }}</option>
                                @endforeach
                            </select></label>
                            <label>State <select class="rounded border-slate-300" name="enabled">
                                <option value="1">Enabled</option>
                                <option value="0" @selected($policy && ! $policy->enabled)>Disabled</option>
                            </select></label>
                        </div>
                        <label class="grid gap-1">Website rules <textarea class="rounded border-slate-300 font-mono" name="rules" rows="3" maxlength="16000">@if($current){{ implode("\n", array_map([\App\Services\WebsiteRules::class, 'format'], json_decode($current->rules, true))) }}@endif</textarea></label>
                        <div class="flex flex-wrap items-center gap-3">
                            <button class="rounded bg-indigo-700 px-3 py-1 text-white">{{ $policy ? 'Publish next version' : 'Create policy' }}</button>
                            @if ($policy)
                                <label>Version history <select class="rounded border-slate-300" name="restore">
                                    <option value="">Current editor</option>
                                    @foreach ($versions[$policy->id] as $version)
                                        <option value="{{ $version->version }}">v{{ $version->version }} · {{ $version->mode }} · {{ $version->created_at }}</option>
                                    @endforeach
                                </select></label>
                                <span class="text-sm text-slate-600">Selecting a version restores it as a new version.</span>
                            @endif
                        </div>
                    </form>
                @endforeach
            </section>
            <section class="space-y-4 rounded-xl border bg-white p-5">
                <h2 class="text-lg font-semibold">Assignments</h2>
                <p class="text-sm text-slate-600">Device assignments take precedence over group and platform assignments. Platform assignments apply to devices explicitly enrolled in Website Management below.</p>
                @foreach (['platform' => ['android' => 'Android', 'windows' => 'Windows'], 'group' => $groups->pluck('name', 'id'), 'device' => $devices->getCollection()->whereIn('id', $states->keys())->pluck('name', 'id')] as $kind => $targets)
                    @foreach ($targets as $target => $label)
                        <form class="flex flex-wrap items-center gap-3" method="POST" action="{{ route('admin.website-management.assign', $organization) }}">
                            @csrf
                            <input type="hidden" name="kind" value="{{ $kind }}">
                            <input type="hidden" name="target" value="{{ $target }}">
                            <label class="flex items-center gap-3"><span class="min-w-36">{{ ucfirst($kind) }} · {{ $label }}</span>
                                <select class="rounded border-slate-300" name="policy_id">
                                    <option value="">No assignment</option>
                                    @foreach ($policies as $policy)
                                        <option value="{{ $policy->id }}" @selected($assignments->where('kind', $kind)->firstWhere('target', (string) $target)?->policy_id == $policy->id)>{{ $policy->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <button class="rounded border px-3 py-1">Save assignment</button>
                        </form>
                    @endforeach
                @endforeach
                <details>
                    <summary class="font-medium">Recent assignment history</summary>
                    @forelse ($history as $entry)
                        <div class="mt-2 border-t pt-2 text-sm">
                            {{ $entry->created_at }} · administrator #{{ $entry->user_id }} · {{ $entry->meta['kind'] ?? '' }} {{ $entry->meta['target'] ?? '' }} · policy {{ $entry->meta['previous_policy_id'] ?? 'none' }} → {{ $entry->meta['policy_id'] ?? 'none' }}
                        </div>
                    @empty
                        <p class="mt-2 text-sm text-slate-600">No assignment changes yet.</p>
                    @endforelse
                </details>
            </section>
            <section class="space-y-4 rounded-xl border bg-white p-5">
                <div class="flex items-center justify-between">
                    <h2 class="text-lg font-semibold">Devices and compliance</h2>
                    <a class="font-medium text-indigo-700" href="{{ route('admin.website-management.export', $organization) }}">Download CSV</a>
                </div>
                <p class="text-sm text-slate-600">Enrolling a device here associates it with this organization. Android reports Work Browser scope. Windows reports registry state.</p>
                @foreach ($devices as $device)
                    @php($state = $states->get($device->id))
                    <div class="flex flex-wrap items-center justify-between gap-3 border-t pt-3">
                        <div>
                            <div class="font-medium">{{ $device->name }} · {{ $device->device_uid }}</div>
                            <div class="text-sm text-slate-600">{{ $device->platform }} · {{ $state ? \App\Http\Controllers\Admin\WebsitePolicyController::displayStatus($state, $revision) : 'Unassigned' }} {{ $state?->scope }} {{ $state?->reason }} {{ $state?->reported_at }}</div>
                        </div>
                        <form class="flex items-center gap-2" method="POST" action="{{ route('admin.website-management.bind', $organization) }}">
                            @csrf
                            <input type="hidden" name="device_id" value="{{ $device->id }}">
                            <label>Group <select class="rounded border-slate-300" name="group_id">
                                <option value="">No group</option>
                                @foreach ($groups as $group)
                                    <option value="{{ $group->id }}" @selected($state?->group_id == $group->id)>{{ $group->name }}</option>
                                @endforeach
                            </select></label>
                            <button class="rounded border px-3 py-1">{{ $state ? 'Update group' : 'Enroll in Website Management' }}</button>
                        </form>
                    </div>
                @endforeach
                {{ $devices->links() }}
            </section>
            <section class="space-y-4 rounded-xl border bg-white p-5">
                <div class="flex items-center justify-between">
                    <h2 class="text-lg font-semibold">Website access observations</h2>
                    <a class="text-indigo-700" href="{{ route('admin.website-management.export-access', ['organization' => $organization, 'decision' => request('decision')]) }}">Download access CSV</a>
                </div>
                <p class="text-sm text-slate-600">Shows the latest reported Android Work Browser observations. Chrome and Edge policy application provides no website access observations.</p>
                <form method="GET" class="flex gap-3">
                    <input type="hidden" name="organization" value="{{ $organization }}">
                    <label>Decision <select name="decision" class="rounded border-slate-300">
                        <option value="">All</option>
                        <option value="allowed" @selected(request('decision') === 'allowed')>Allowed</option>
                        <option value="blocked" @selected(request('decision') === 'blocked')>Blocked</option>
                    </select></label>
                    <button class="rounded border px-3 py-1">Filter observations</button>
                </form>
                @forelse ($events as $event)
                    <div class="border-t pt-2 text-sm">{{ $event->device_uid }} · {{ $event->host }} · {{ $event->decision }} · {{ $event->observed_at }} · {{ $event->policy_name ?? 'Policy revision '.$event->revision }} {{ $event->policy_version ? 'v'.$event->policy_version : '' }}</div>
                @empty
                    <p class="text-sm text-slate-600">No observations match this filter.</p>
                @endforelse
            </section>
        @else
            <p class="rounded-xl border bg-white p-5 text-slate-600">Organization membership is required to manage website policies.</p>
        @endif
    </div>
</x-layouts.admin>
