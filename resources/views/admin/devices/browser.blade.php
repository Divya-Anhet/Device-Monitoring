<x-layouts.admin :title="'Chrome Activity - ' . $device->name" headerTitle="Chrome Activity">
    <div class="space-y-6">
        <div>
            <a href="{{ route('admin.devices.show', $device) }}" class="text-sm font-semibold text-indigo-700">Back to device</a>
            <h1 class="mt-2 text-2xl font-bold text-slate-900">Chrome Activity</h1>
            <p class="text-sm text-slate-600">{{ $device->name }} &middot; {{ $device->device_uid }}</p>
        </div>

        @if (session('status'))
            <p role="status" class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('status') }}</p>
        @endif

        @if ($device->isEnrolled() && $device->employee_id && $device->api_token_hash)
            <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
                <h2 class="font-semibold text-slate-900">Browser extension setup</h2>
                @if ($device->platform === 'android')
                    <p class="text-sm text-slate-600">Use a separate work browser profile with an Android browser that supports both extension history and download APIs. Install the reporting extension in that browser, then enable it with the server URL, device ID, and browser key below. Standard Chrome for Android uses a desktop-only extension flow.</p>
                @else
                    <p class="text-sm text-slate-600">Share the server URL, device ID and key with the assigned employee to enable Chrome reporting on their work profile.</p>
                @endif
                @if (session('browser_token'))
                    <dl class="space-y-2 text-sm">
                        <div><dt class="font-semibold">Server URL</dt><dd class="break-all font-mono">{{ request()->getSchemeAndHttpHost() }}</dd></div>
                        <div><dt class="font-semibold">Device ID</dt><dd class="font-mono">{{ $device->device_uid }}</dd></div>
                        <div><dt class="font-semibold">Browser key</dt><dd class="break-all font-mono">{{ session('browser_token') }}</dd></div>
                    </dl>
                @endif
                <div class="flex flex-wrap gap-3">
                    <form method="POST" action="{{ route('admin.devices.browser.issue-token', $device) }}">
                        @csrf
                        <button class="rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white">
                            {{ $device->browser_token_hash ? 'Replace browser key' : 'Generate browser key' }}
                        </button>
                    </form>
                    @if ($device->browser_token_hash)
                        <form method="POST" action="{{ route('admin.devices.browser.revoke-token', $device) }}">
                            @csrf
                            @method('DELETE')
                            <button class="rounded-lg border border-rose-200 px-3 py-2 text-sm font-semibold text-rose-700">Revoke browser key</button>
                        </form>
                    @endif
                </div>
            </section>
        @endif

        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
            <nav aria-label="Chrome activity types" class="flex gap-5 border-b border-slate-200 px-4 py-3 text-sm">
                @foreach (['visit' => 'Browser History', 'download' => 'Download History'] as $filter => $label)
                    <a href="{{ route('admin.devices.browser', [$device, 'type' => $filter]) }}"
                        @if ($type === $filter) aria-current="page" @endif
                        class="{{ $type === $filter ? 'font-bold text-indigo-700' : 'text-slate-600' }}">{{ $label }}</a>
                @endforeach
            </nav>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-slate-600">
                        <tr>
                            <th scope="col" id="browser-activity-time-heading" class="px-4 py-3">Time (UTC)</th>
                            <th scope="col" class="px-4 py-3">Employee</th>
                            @if ($type === 'visit')
                                <th scope="col" class="px-4 py-3">Page visited</th>
                            @else
                                <th scope="col" class="px-4 py-3">File name</th>
                                <th scope="col" class="px-4 py-3">Extension</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($events as $event)
                            <tr>
                                <td class="whitespace-nowrap px-4 py-3">
                                    @php($occurredAt = \Carbon\CarbonImmutable::parse($event->occurred_at, 'UTC'))
                                    <time data-browser-activity-time datetime="{{ $occurredAt->toIso8601String() }}">
                                        {{ $occurredAt->format('M d, Y H:i:s') }}
                                    </time>
                                </td>
                                <td class="px-4 py-3">{{ $event->employee_name ?? 'Unassigned' }}</td>
                                @if ($type === 'visit')
                                    <td class="max-w-xl break-all px-4 py-3">{{ $event->url }}</td>
                                @else
                                    <td class="max-w-xl break-all px-4 py-3">{{ $event->file_name }}</td>
                                    <td class="break-all px-4 py-3">{{ $event->file_extension ?? 'None' }}</td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $type === 'visit' ? 3 : 4 }}" class="px-4 py-6 text-slate-500">No {{ $type === 'visit' ? 'visits' : 'completed downloads' }} reported yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($events->hasPages())
                <div class="border-t border-slate-200 p-4">{{ $events->links() }}</div>
            @endif
        </section>
    </div>
    <script>
        (() => {
            const formatter = new Intl.DateTimeFormat('en-GB', {
                day: '2-digit', month: 'short', year: 'numeric',
                hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
            });

            for (const time of document.querySelectorAll('time[data-browser-activity-time]')) {
                time.textContent = formatter.format(new Date(time.dateTime));
            }

            const heading = document.getElementById('browser-activity-time-heading');
            heading.textContent = 'Time (' + formatter.resolvedOptions().timeZone + ')';
        })();
    </script>
</x-layouts.admin>
