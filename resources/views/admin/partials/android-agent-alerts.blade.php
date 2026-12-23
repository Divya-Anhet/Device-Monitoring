@if ($androidAgentAlerts->isNotEmpty())
    <section class="rounded-xl border border-amber-200 bg-amber-50 p-4 shadow-xs">
        <h2 class="text-sm font-semibold text-amber-900">Android agents stopped checking in ({{ $androidAgentAlerts->count() }})</h2>
        <p class="mt-1 text-xs text-amber-900">Check whether Device Agent is still installed and running and whether the device has a network connection.</p>
        <ul class="mt-3 space-y-2">
            @foreach ($androidAgentAlerts as $device)
                <li class="rounded-lg border border-amber-200 bg-white/80 px-3 py-2 text-xs text-amber-950">
                    <a href="{{ route('admin.devices.show', $device) }}" class="font-semibold hover:underline">
                        {{ $device->name }} ({{ $device->device_uid }})
                    </a>
                    &middot; {{ $device->employee?->name ?? 'Unassigned' }}
                    &middot; last check-in {{ $device->last_seen_at->diffForHumans() }}
                </li>
            @endforeach
        </ul>
    </section>
@endif
