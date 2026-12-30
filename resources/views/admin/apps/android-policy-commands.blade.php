<section class="rounded-xl border border-slate-200 bg-white p-5">
    <h2 class="mb-3 text-lg font-semibold">Policy command history</h2>
    <p class="mb-3 text-sm text-slate-600">Assigned devices synchronize policy on their next authenticated check-in.</p>
    @forelse ($policyCommands as $command)
        <p class="border-t py-2 text-sm">
            #{{ $command->id }} · {{ $command->device?->name ?? 'Device' }}
            · {{ ucfirst($command->status) }}
            @if ($command->payload['version'] ?? null) · Policy version {{ $command->payload['version'] }} @endif
            · Queued {{ \App\Support\DashboardTime::format($command->created_at) }}
            @if ($command->completed_at) · Completed {{ \App\Support\DashboardTime::format($command->completed_at) }} @endif
        </p>
    @empty
        <p class="text-sm text-slate-600">No policy commands recorded yet.</p>
    @endforelse
    {{ $policyCommands->links() }}
    <div class="mt-3 flex flex-wrap gap-4 text-sm text-indigo-700">
        <a href="{{ route('admin.reports.android-kiosk-audit', ['organization_id' => $organization]) }}">Policy and kiosk audit</a>
        <a href="{{ route('admin.reports.android-compliance', ['organization_id' => $organization]) }}">Compliance report</a>
    </div>
</section>
