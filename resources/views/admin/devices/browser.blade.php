<x-layouts.admin :title="'Work Browser & Shared Downloads - ' . $device->name" headerTitle="Work Browser &amp; Shared Downloads">
    <div class="space-y-6">
        <div>
            <a href="{{ route('admin.devices.show', $device) }}" class="text-sm font-semibold text-indigo-700">Back to device</a>
            <h1 class="mt-2 text-2xl font-bold text-slate-900">Work Browser &amp; Shared Downloads</h1>
            <p class="text-sm text-slate-600">{{ $device->name }} &middot; {{ $device->device_uid }}</p>
        </div>

        @if (session('status'))
            <p role="status" class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('status') }}</p>
        @endif

        @if ($device->platform === 'android')
            <section class="rounded-xl border border-slate-200 bg-white p-4 space-y-2">
                <h2 class="text-sm font-semibold text-slate-900">Android Data Sources &amp; Permission Status</h2>
                <div class="grid gap-3 sm:grid-cols-3 text-sm">
                    <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                        <div class="text-xs font-medium text-slate-500">External Android Chrome History</div>
                        <div class="mt-1 font-semibold text-slate-700">Unsupported (Not Collected)</div>
                        <p class="mt-1 text-xs text-slate-500">Android sandboxes external Chrome history; no supported non-root API exists.</p>
                    </div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                        <div class="text-xs font-medium text-slate-500">Managed Work Browser</div>
                        <div class="mt-1 font-semibold text-emerald-700">Supported (Opt-In)</div>
                        <p class="mt-1 text-xs text-slate-500">Captures visited URLs, page titles, and Work Browser downloads with employee consent.</p>
                    </div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                        <div class="text-xs font-medium text-slate-500">Shared Downloads Folder</div>
                        <div class="mt-1 font-semibold {{ $sharedDownloadsPermission === true ? 'text-emerald-700' : ($sharedDownloadsPermission === false ? 'text-amber-700' : 'text-slate-600') }}">
                            @if ($sharedDownloadsPermission === true)
                                Storage Permission Granted
                            @elseif ($sharedDownloadsPermission === false)
                                Permission Required
                            @else
                                Not Reported Yet
                            @endif
                        </div>
                        <p class="mt-1 text-xs text-slate-500">Reports file metadata from public shared Downloads (not Chrome-specific).</p>
                    </div>
                </div>
            </section>
        @endif

        @if ($device->isEnrolled() && $device->employee_id && $device->api_token_hash)
            <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
                <h2 class="font-semibold text-slate-900">Reporting key setup</h2>
                @if ($device->platform === 'android')
                    <p class="text-sm text-slate-600">In Device Agent, open Work Browser and enter the browser key below to enable reporting. Managed Work Browser records page URLs, titles, and Work Browser downloads; Shared Downloads Folder records file metadata when storage access is granted.</p>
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
            <nav aria-label="Browser and download activity types" class="flex flex-wrap items-center justify-between gap-4 border-b border-slate-200 px-4 py-3 text-sm">
                <div class="flex gap-5">
                    @foreach (['visit' => 'Managed Work Browser History', 'download' => 'Downloads & Shared Folder'] as $filter => $label)
                        <a href="{{ route('admin.devices.browser', [$device, 'type' => $filter]) }}"
                            @if ($type === $filter) aria-current="page" @endif
                            class="{{ $type === $filter ? 'font-bold text-indigo-700' : 'text-slate-600' }}">{{ $label }}</a>
                    @endforeach
                </div>
                @if ($type === 'download')
                    <div class="flex items-center gap-3 text-xs">
                        @foreach (['all' => 'All Sources', 'work_browser' => 'Work Browser', 'shared_downloads' => 'Shared Downloads Folder'] as $srcKey => $srcLabel)
                            <a href="{{ route('admin.devices.browser', array_filter([$device, 'type' => 'download', 'source' => $srcKey !== 'all' ? $srcKey : null])) }}"
                                class="rounded-md px-2.5 py-1 {{ ($source ?? 'all') === $srcKey ? 'bg-indigo-50 font-semibold text-indigo-700' : 'text-slate-600 hover:bg-slate-100' }}">{{ $srcLabel }}</a>
                        @endforeach
                    </div>
                @endif
            </nav>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-slate-600">
                        <tr>
                            <th scope="col" id="browser-activity-time-heading" class="px-4 py-3">Time (UTC)</th>
                            <th scope="col" class="px-4 py-3">Employee</th>
                            <th scope="col" class="px-4 py-3">Source</th>
                            @if ($type === 'visit')
                                <th scope="col" class="px-4 py-3">Page title</th>
                                <th scope="col" class="px-4 py-3">Page visited</th>
                            @else
                                <th scope="col" class="px-4 py-3">File name</th>
                                <th scope="col" class="px-4 py-3">Size</th>
                                <th scope="col" class="px-4 py-3">MIME type</th>
                                <th scope="col" class="px-4 py-3">Download URL</th>
                                <th scope="col" class="px-4 py-3">Status</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($events as $event)
                            @php($eventSource = $event->source ?? 'work_browser')
                            <tr>
                                <td class="whitespace-nowrap px-4 py-3">
                                    @php($occurredAt = \Carbon\CarbonImmutable::parse($event->occurred_at, 'UTC'))
                                    <time data-browser-activity-time datetime="{{ $occurredAt->toIso8601String() }}">
                                        {{ $occurredAt->format('M d, Y H:i:s') }}
                                    </time>
                                </td>
                                <td class="px-4 py-3">{{ $event->employee_name ?? 'Unassigned' }}</td>
                                <td class="whitespace-nowrap px-4 py-3">
                                    @if ($eventSource === 'shared_downloads')
                                        <span class="inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800">Shared Downloads Folder</span>
                                    @elseif ($eventSource === 'extension')
                                        <span class="inline-flex rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">Browser Extension</span>
                                    @else
                                        <span class="inline-flex rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-700">Work Browser</span>
                                    @endif
                                </td>
                                @if ($type === 'visit')
                                    <td class="max-w-xs break-words px-4 py-3 text-slate-700">{{ $event->page_title ?? '—' }}</td>
                                    <td class="max-w-xl break-all px-4 py-3">{{ $event->url }}</td>
                                @else
                                    <td class="max-w-xs break-all px-4 py-3 font-medium text-slate-900">{{ $event->file_name }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-slate-600">
                                        @if ($event->file_size !== null)
                                            {{ \Illuminate\Support\Number::fileSize((int) $event->file_size) }}
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-slate-600">{{ $event->mime_type ?? ($event->file_extension ? '.' . $event->file_extension : '—') }}</td>
                                    <td class="max-w-xs break-all px-4 py-3 text-slate-600">{{ $event->download_url ?? '—' }}</td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        @if (($event->download_status ?? null) === 'failed')
                                            <span class="inline-flex rounded-full bg-rose-50 px-2 py-0.5 text-xs font-medium text-rose-700">Failed</span>
                                        @elseif (($event->download_status ?? null) === 'completed')
                                            <span class="inline-flex rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700">Completed</span>
                                        @else
                                            —
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $type === 'visit' ? 5 : 8 }}" class="px-4 py-6 text-slate-500">No {{ $type === 'visit' ? 'Work Browser visits' : 'download records' }} reported yet.</td></tr>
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
