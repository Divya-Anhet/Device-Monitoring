<x-layouts.admin :title="'Remote Support - '.$device->name" headerTitle="Remote Support">
    <div class="mx-auto max-w-4xl space-y-5">
        <a href="{{ route('admin.devices.show', $device) }}" class="text-sm font-semibold text-indigo-700">Back to {{ $device->name }}</a>

        @if (session('status'))
            <p role="status" class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('status') }}</p>
        @endif

        <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-base font-semibold">Device setup</h2>
            <p class="text-sm text-slate-600">Use the ID shown in RustDesk on this device. Configure both RustDesk clients for your organization’s server and use click confirmation for incoming connections.</p>
            <form method="POST" action="{{ route('admin.devices.remote-support.register', $device) }}" class="flex flex-wrap items-end gap-3">
                @csrf
                @method('PATCH')
                <label class="text-sm font-semibold">RustDesk ID
                    <input name="rustdesk_peer_id" value="{{ old('rustdesk_peer_id', $device->rustdesk_peer_id) }}" maxlength="32"
                        class="mt-1 block rounded-lg border border-slate-300 px-3 py-2 font-mono text-sm">
                </label>
                <button class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold">Save device ID</button>
            </form>
            @error('rustdesk_peer_id') <p role="alert" class="text-sm text-rose-700">{{ $message }}</p> @enderror
        </section>

        <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-base font-semibold">Support request</h2>
            @if ($openSession)
                <p class="text-sm text-slate-700">
                    @switch($openSession->status)
                        @case('requested') Waiting for the employee to accept in Device Agent. @break
                        @case('approved') Employee accepted. RustDesk will ask them to confirm the incoming connection. @break
                        @case('handed_off') RustDesk handoff opened. Use RustDesk to verify and end the connection. @break
                    @endswitch
                </p>
                <div class="flex flex-wrap gap-3">
                    @if ($openSession->requested_by === auth()->id())
                        @if ($openSession->status !== 'requested' && $reason === null)
                            <form method="POST" action="{{ route('admin.devices.remote-support.launch', [$device, $openSession]) }}">
                                @csrf
                                <button class="rounded-lg bg-indigo-700 px-3 py-2 text-sm font-semibold text-white">Continue to RustDesk</button>
                            </form>
                        @endif
                        <form method="POST" action="{{ route('admin.devices.remote-support.close', [$device, $openSession]) }}">
                            @csrf
                            <button class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold">Close dashboard request</button>
                        </form>
                    @endif
                    <a href="{{ route('admin.devices.remote-support', $device) }}" class="self-center text-sm font-semibold text-indigo-700">Refresh status</a>
                </div>
            @elseif ($reason === null)
                <form method="POST" action="{{ route('admin.devices.remote-support.store', $device) }}">
                    @csrf
                    <button class="rounded-lg bg-indigo-700 px-3 py-2 text-sm font-semibold text-white">Start Remote Support</button>
                </form>
            @endif
            @if ($reason !== null) <p class="text-sm text-slate-600">{{ $reason }}</p> @endif
        </section>

        <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-base font-semibold">Request history</h2>
            <ul class="divide-y divide-slate-200 text-sm">
                @forelse ($history as $entry)
                    @php($expired = in_array($entry->status, \App\Models\RemoteSupportSession::OPEN, true) && $entry->expires_at->isPast() && ! $entry->provider_started_at)
                    <li class="py-2">
                        #{{ $entry->id }} &middot; {{ $entry->requester?->name ?? 'Former administrator' }}
                        &middot; {{ \App\Support\DashboardTime::format($entry->created_at) }}
                        &middot; {{ $expired ? 'Expired' : str_replace('_', ' ', ucfirst($entry->status)) }}
                        @if ($entry->provider_started_at)
                            <div class="mt-1 text-slate-600">
                                RustDesk connected {{ \App\Support\DashboardTime::format($entry->provider_started_at) }}
                                @if ($entry->provider_ended_at)
                                    &middot; disconnected {{ \App\Support\DashboardTime::format($entry->provider_ended_at) }}
                                    &middot; {{ $entry->provider_ended_at->timestamp - $entry->provider_started_at->timestamp }}s
                                @endif
                            </div>
                        @endif
                        @if ($auditAvailable && $entry->handed_off_at && $entry->requested_by === auth()->id() && ! $entry->provider_ended_at)
                            <form method="POST" action="{{ route('admin.devices.remote-support.verify', [$device, $entry]) }}"
                                class="mt-2 flex flex-wrap items-end gap-2">
                                @csrf
                                <label>Controlling client’s RustDesk ID
                                    <input name="controller_peer_id" required maxlength="32" value="{{ $entry->controller_peer_id }}"
                                        class="block rounded border border-slate-300 px-2 py-1">
                                </label>
                                <button class="rounded border border-slate-300 px-2 py-1 font-semibold">Check RustDesk connection</button>
                            </form>
                        @endif
                    </li>
                @empty
                    <li class="py-2 text-slate-600">No remote support requests yet.</li>
                @endforelse
            </ul>
        </section>
    </div>
</x-layouts.admin>
