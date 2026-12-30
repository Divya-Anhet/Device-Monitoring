@if ($kioskTargets->isNotEmpty())
    @php
        $storedSyncTimes = $kioskInventory->flatten(1)->groupBy('device_id')
            ->map(fn ($rows) => $rows->max('updated_at'));
    @endphp
    <div class="mb-4 divide-y rounded border px-3 text-sm">
        @foreach ($kioskTargets as $target)
            @php
                $lastSync = $target->inventory_synced_at ?? $storedSyncTimes->get($target->device_id);
                $canRefresh = app(\App\Services\AndroidPolicySync::class)->supports($target)
                    && $target->device?->isEnrolled() && ($target->capabilities['inventory_refresh'] ?? false);
                $online = $target->device?->isOnline();
            @endphp
            <div class="flex flex-wrap items-center justify-between gap-2 py-2">
                <div>
                    <div class="font-medium">{{ $target->device?->name ?? '#'.$target->device_id }} · {{ $online ? 'Online' : 'Offline' }}</div>
                    <div>Last successful inventory sync {{ \App\Support\DashboardTime::format($lastSync) ?? 'never' }}</div>
                    @if (! $canRefresh)
                        <div>Refresh requires a supported Device Owner and an updated Android Agent check-in.</div>
                    @elseif ($target->inventory_refresh_completed_at)
                        <div>Refresh completed {{ \App\Support\DashboardTime::format($target->inventory_refresh_completed_at) }}.</div>
                    @elseif ($target->pendingInventoryRefresh())
                        <div>{{ $online ? 'Waiting for the device to send inventory.' : 'Device offline. Waiting for it to reconnect.' }}
                            <a class="underline" href="{{ request()->fullUrl() }}">Check refresh status</a>
                        </div>
                    @elseif ($target->inventory_refresh_requested_at)
                        <div>Refresh expired without an inventory response. Check connectivity and Android Agent logs, then retry.</div>
                    @endif
                </div>
                @if ($canRefresh)
                    <form method="POST" action="{{ route('admin.android-apps.inventory.refresh', [$organization, $target->device_id]) }}">
                        @csrf
                        <button class="rounded border px-3 py-2 disabled:opacity-50" @disabled($target->pendingInventoryRefresh())>
                            Request fresh inventory
                        </button>
                    </form>
                @endif
            </div>
        @endforeach
    </div>
@endif
