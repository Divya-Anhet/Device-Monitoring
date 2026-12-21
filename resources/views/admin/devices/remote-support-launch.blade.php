<x-layouts.admin :title="'Remote Support - '.$device->name" headerTitle="RustDesk handoff">
    <div class="mx-auto max-w-2xl space-y-4 rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="text-base font-semibold">Connect to {{ $device->name }}</h2>
        <p class="text-sm text-slate-700">The employee approved request #{{ $session->id }}. Ask them to confirm the incoming connection in RustDesk as well.</p>
        <p class="text-sm">RustDesk ID <strong class="font-mono">{{ $session->peer_id }}</strong></p>
        <a href="rustdesk://connection/new/{{ $session->peer_id }}" class="inline-flex rounded-lg bg-indigo-700 px-3 py-2 text-sm font-semibold text-white">Open RustDesk</a>
        <p class="text-sm text-slate-600">If the link does not open, enter the ID in your RustDesk client. Disconnect in RustDesk when finished, then close the dashboard request.</p>
        <a href="{{ route('admin.devices.remote-support', $device) }}" class="inline-block text-sm font-semibold text-indigo-700">Back to request status</a>
    </div>
</x-layouts.admin>
