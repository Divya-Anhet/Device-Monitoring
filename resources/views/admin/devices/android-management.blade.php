<x-layouts.admin title="Android management enrollment" headerTitle="Android management enrollment">
    <section class="mx-auto max-w-3xl space-y-4 rounded-xl border border-slate-200 bg-white p-6">
        <a href="{{ route('admin.devices.show', $device) }}" class="text-sm font-semibold text-indigo-700">Back to device</a>
        <h1 class="text-xl font-semibold">{{ $device->name }} ? {{ $device->device_uid }}</h1>
        @if (config('android_management.enterprise_apps_enabled') && config('android_management.policies_enabled'))
            <a href="{{ route('admin.android-apps.index', $management->organization_id) }}" class="block text-sm font-semibold text-indigo-700">Enterprise Android apps and security</a>
        @endif
        <dl class="space-y-2 text-sm">
            <div><dt class="font-semibold">Management enrollment</dt><dd>{{ ucfirst(str_replace('_', ' ', $management->state)) }}</dd></div>
            <div><dt class="font-semibold">Last management check-in</dt><dd>{{ $management->reported_at?->toIso8601String() ?? 'None' }}</dd></div>
            @if ($management->capabilities)
                <div><dt class="font-semibold">Last reported Android API</dt><dd>{{ $management->capabilities['sdk_int'] }}</dd></div>
                <div><dt class="font-semibold">Last reported Device Owner status</dt><dd>{{ $management->capabilities['device_owner'] ? 'Yes' : 'No' }}</dd></div>
            @endif
        </dl>
        @if (!$device->isRevoked())
            <form method="POST" action="{{ route('admin.devices.android-management.issue', $device) }}">
                @csrf
                <button class="rounded-lg bg-indigo-700 px-4 py-2 text-sm font-semibold text-white">Issue 15-minute enrollment ticket</button>
            </form>
        @endif
        @if ($token)
            <div class="space-y-3 rounded-lg border border-amber-200 bg-amber-50 p-4">
                <p class="text-sm">Scan the QR in Android Setup Wizard on the authorized device. For recovery on a tablet where Device Agent is already Device Owner, enter the ticket in Device Agent.</p>
                <div class="inline-flex bg-white p-3">{!! \SimpleSoftwareIO\QrCode\Facades\QrCode::size(260)->generate($qr) !!}</div>
                <p class="break-all font-mono text-sm">{{ $token }}</p>
            </div>
        @endif
    </section>
</x-layouts.admin>
