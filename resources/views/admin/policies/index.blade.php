<x-layouts.admin :title="'Policy Profiles - ' . config('app.name')" headerTitle="Policy Profiles & Website Blocking">
    <div class="max-w-6xl mx-auto space-y-6">
        <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-xs">
            <h2 class="text-base font-semibold text-slate-900 mb-4">Create Policy Profile</h2>
            <form method="POST" action="{{ route('admin.policies.store') }}" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                @csrf
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">Profile Name</label>
                    <input type="text" name="name" required placeholder="e.g. Standard Web Policy" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">Platform</label>
                    <select name="platform" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        <option value="windows">Windows (Chrome & Edge)</option>
                        <option value="android">Android (Chrome + Browser Allowlist)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">Blocked URLs / Domains (one per line)</label>
                    <textarea name="blocked_urls" rows="3" placeholder="facebook.com&#10;*.tiktok.com" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono"></textarea>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">Allowed Android Browsers (package IDs)</label>
                    <textarea name="allowed_browsers" rows="3" placeholder="com.android.chrome&#10;com.company.deviceagent" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono"></textarea>
                </div>
                <div class="flex flex-wrap items-center gap-4">
                    <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="disable_incognito" value="1" checked class="rounded border-slate-300">
                        <span>Disable Incognito / InPrivate browsing</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="location_tracking_enabled" value="1" class="rounded border-slate-300">
                        <span>Android Location (Opt-In)</span>
                    </label>
                    <div class="inline-flex items-center gap-1.5">
                        <label class="text-xs text-slate-600">Interval (s)</label>
                        <input type="number" name="location_interval_seconds" value="300" min="60" max="86400" class="w-20 rounded-lg border border-slate-300 px-2 py-1 text-xs">
                    </div>
                </div>
                <div class="flex justify-end">
                    <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">Create Profile</button>
                </div>
            </form>
        </div>

        @foreach ($profiles as $profile)
            <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-xs space-y-4">
                <div class="flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">{{ $profile->name }} <span class="ml-2 text-xs font-mono text-indigo-600">v{{ $profile->version }} ({{ strtoupper($profile->platform) }})</span></h3>
                        <p class="text-xs text-slate-500 mt-1">Blocked: {{ implode(', ', $profile->settings['blocked_urls'] ?? []) ?: 'None' }} | Incognito disabled: {{ ($profile->settings['disable_incognito'] ?? false) ? 'Yes' : 'No' }}</p>
                    </div>
                    <form method="POST" action="{{ route('admin.policies.destroy', $profile) }}" onsubmit="return confirm('Delete policy {{ $profile->name }}?');">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="text-xs font-semibold text-rose-600 hover:text-rose-800">Delete</button>
                    </form>
                </div>

                <form method="POST" action="{{ route('admin.policies.assign', $profile) }}" class="flex flex-wrap items-center gap-2 pt-2 border-t border-slate-100">
                    @csrf
                    <select name="target_type" class="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs">
                        <option value="device">Device</option>
                        <option value="employee">Employee</option>
                        <option value="zone">Zone</option>
                        <option value="location">Location</option>
                    </select>
                    <input type="number" name="target_id" min="1" required placeholder="Target ID" class="w-28 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs">
                    <button type="submit" class="rounded-lg border border-indigo-300 bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-100">Assign</button>
                </form>

                @if ($profile->statuses->isNotEmpty())
                    <div class="text-xs text-slate-600 pt-2 border-t border-slate-100">
                        <span class="font-semibold">Device Statuses:</span>
                        @foreach ($profile->statuses as $st)
                            <span class="inline-flex items-center gap-1 rounded px-2 py-0.5 bg-slate-100 mr-2">
                                {{ $st->device?->device_uid ?? $st->device_id }}: <strong>{{ $st->status }}</strong> (v{{ $st->applied_version }})
                            </span>
                        @endforeach
                    </div>
                @endif
            </div>
        @endforeach
    </div>
</x-layouts.admin>
