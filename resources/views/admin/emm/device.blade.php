<x-layouts.admin :title="'EMM Device - ' . ($emmDevice->device_name ?? $emmDevice->external_device_id)" headerTitle="EMM Device Management">
    <div class="space-y-6">
        <div>
            <a href="{{ route('admin.emm.index') }}" class="text-sm font-semibold text-indigo-700">Back to Android EMM</a>
            <h1 class="mt-2 text-2xl font-bold text-slate-900">{{ $emmDevice->device_name ?? $emmDevice->external_device_id }}</h1>
            <p class="text-sm text-slate-600">
                External ID: <span class="font-mono">{{ $emmDevice->external_device_id }}</span> &middot;
                Mode: {{ $emmDevice->enrollment_mode }} &middot;
                Status: {{ $emmDevice->status }} &middot;
                Last Synced: {{ $emmDevice->last_synced_at?->diffForHumans() ?? 'Never' }}
            </p>
        </div>

        @if (session('status'))
            <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('status') }}</div>
        @endif
        @if (session('error'))
            <div class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{{ session('error') }}</div>
        @endif

        <!-- Device Actions (Apps, Lock, Gated Wipe) -->
        <section class="rounded-xl border border-slate-200 bg-white p-5 space-y-4">
            <h2 class="text-base font-bold text-slate-900">Remote Actions &amp; App Management</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <form method="POST" action="{{ route('admin.emm.devices.commands', $emmDevice) }}" class="space-y-2 rounded-lg border border-slate-200 p-3">
                    @csrf
                    <div class="text-xs font-bold text-slate-800">Install / Uninstall Apps (ManageEngine App IDs)</div>
                    <input type="text" name="app_ids_csv" required placeholder="e.g. 101,102" class="w-full rounded border border-slate-300 px-2.5 py-1.5 text-xs">
                    <div class="flex gap-2">
                        <button type="submit" name="command_type" value="install_app" class="rounded bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white">Install Apps</button>
                        <button type="submit" name="command_type" value="uninstall_app" class="rounded bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white">Uninstall Apps</button>
                    </div>
                </form>

                <form method="POST" action="{{ route('admin.emm.devices.commands', $emmDevice) }}" class="space-y-2 rounded-lg border border-slate-200 p-3">
                    @csrf
                    <div class="text-xs font-bold text-slate-800">Block / Unblock Apps (ManageEngine App Group IDs)</div>
                    <input type="text" name="app_group_ids_csv" required placeholder="e.g. 501,502" class="w-full rounded border border-slate-300 px-2.5 py-1.5 text-xs">
                    <div class="flex gap-2">
                        <button type="submit" name="command_type" value="block_app" class="rounded bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white">Block Apps</button>
                        <button type="submit" name="command_type" value="unblock_app" class="rounded border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700">Unblock Apps</button>
                    </div>
                </form>
            </div>

            <div class="flex flex-wrap items-center gap-3 pt-2 border-t border-slate-100">
                <form method="POST" action="{{ route('admin.emm.devices.commands', $emmDevice) }}">
                    @csrf
                    <input type="hidden" name="command_type" value="lock">
                    <button type="submit" class="rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-semibold text-white">Remote Lock</button>
                </form>

                @if ($emmWipeEnabled)
                    <form method="POST" action="{{ route('admin.emm.devices.commands', $emmDevice) }}" class="flex flex-wrap items-center gap-2 rounded-lg border border-rose-200 bg-rose-50 p-2">
                        @csrf
                        <input type="hidden" name="command_type" value="wipe">
                        <input type="text" name="confirm_device_name" required placeholder="{{ $emmDevice->device_name ?? $emmDevice->external_device_id }}" class="rounded border border-rose-300 px-2 py-1 text-xs">
                        <input type="password" name="password" required placeholder="Admin password" class="rounded border border-rose-300 px-2 py-1 text-xs">
                        <button type="submit" onclick="return confirm('Factory wipe this EMM device?');" class="rounded bg-rose-600 px-3 py-1 text-xs font-semibold text-white">Wipe Device</button>
                    </form>
                @else
                    <span class="text-xs text-slate-500">EMM Remote Wipe is disabled (<code>EMM_WIPE_ENABLED=false</code>).</span>
                @endif
            </div>
        </section>

        <!-- Policy Compliance -->
        <section class="rounded-xl border border-slate-200 bg-white overflow-hidden">
            <div class="border-b border-slate-200 px-5 py-3 flex items-center justify-between">
                <h2 class="text-base font-bold text-slate-900">Policy Compliance</h2>
                <form method="POST" action="{{ route('admin.emm.devices.sync-compliance', $emmDevice) }}">
                    @csrf
                    <button type="submit" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">Sync Compliance</button>
                </form>
            </div>
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-slate-600">
                    <tr>
                        <th class="px-4 py-3">Policy</th>
                        <th class="px-4 py-3">Version</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3">Error / Note</th>
                        <th class="px-4 py-3">Last Synced</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($emmDevice->assignments->sortByDesc('id') as $assignment)
                        <tr>
                            <td class="px-4 py-3 font-medium">{{ $assignment->policy?->name ?? 'Policy' }}</td>
                            <td class="px-4 py-3 font-mono text-xs">v{{ $assignment->version?->version ?? '?' }}</td>
                            <td class="px-4 py-3">
                                <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $assignment->compliance_status === 'applied' ? 'bg-emerald-50 text-emerald-700' : ($assignment->compliance_status === 'failed' ? 'bg-rose-50 text-rose-700' : 'bg-amber-50 text-amber-800') }}">
                                    {{ ucfirst($assignment->compliance_status) }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-xs text-slate-600">{{ $assignment->error_reason ?? '—' }}</td>
                            <td class="px-4 py-3 text-xs text-slate-500">{{ $assignment->last_synced_at?->diffForHumans() ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-5 text-slate-500">No policies assigned yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>

        <!-- Command History -->
        <section class="rounded-xl border border-slate-200 bg-white overflow-hidden">
            <div class="border-b border-slate-200 px-5 py-3">
                <h2 class="text-base font-bold text-slate-900">EMM Command History</h2>
            </div>
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-slate-600">
                    <tr>
                        <th class="px-4 py-3">Command</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3">Error / Reason</th>
                        <th class="px-4 py-3">Issued By</th>
                        <th class="px-4 py-3">Time</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($emmDevice->commands as $cmd)
                        <tr>
                            <td class="px-4 py-3 font-mono text-xs">{{ $cmd->command_type }}</td>
                            <td class="px-4 py-3 text-xs font-semibold">{{ ucfirst($cmd->status) }}</td>
                            <td class="px-4 py-3 text-xs text-slate-600">{{ $cmd->error_reason ?? '—' }}</td>
                            <td class="px-4 py-3 text-xs">{{ $cmd->issuer?->name ?? 'System' }}</td>
                            <td class="px-4 py-3 text-xs text-slate-500">{{ $cmd->created_at?->diffForHumans() }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-5 text-slate-500">No EMM commands issued yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    </div>
</x-layouts.admin>
