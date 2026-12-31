<x-layouts.admin :title="'Screen View #' . $session->id . ' - ' . config('app.name')" headerTitle="Authorized Screen View">
    <div
        class="max-w-6xl mx-auto space-y-5"
        x-data="screenSessionViewer(
            @js($initialStatus),
            '{{ route('admin.screen-sessions.status', $session) }}',
            '{{ route('admin.screen-sessions.frame', $session) }}',
            {{ (int) $frameIntervalMs }}
        )"
        x-init="start()"
    >
        <!-- Top Navigation & Stop Control -->
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <a href="{{ route('admin.devices.show', $session->device) }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-slate-800 transition">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18" />
                </svg>
                Back to {{ $session->device?->name ?? 'Device' }}
            </a>

            <div class="flex items-center gap-3">
                <div class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs text-slate-600 shadow-xs">
                    <span class="text-slate-400">Frames:</span>
                    <span class="font-mono font-semibold text-slate-900" x-text="state.frame_count ?? 0">{{ $session->frame_count }}</span>
                    <span class="text-slate-300">|</span>
                    <span class="text-slate-400">Remaining:</span>
                    <span class="font-mono font-semibold text-slate-900" x-text="formatSeconds(state.seconds_remaining)">
                        {{ $initialStatus['seconds_remaining'] !== null ? gmdate('i:s', $initialStatus['seconds_remaining']) : '—' }}
                    </span>
                </div>

                <form
                    x-show="isOpen()"
                    @if (! $session->isOpen()) style="display: none;" @endif
                    method="POST"
                    action="{{ route('admin.screen-sessions.stop', $session) }}"
                    onsubmit="return confirm('Stop screen viewing session now?');"
                >
                    @csrf
                    <button
                        type="submit"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-rose-600 px-3.5 py-2 text-sm font-semibold text-white shadow-xs hover:bg-rose-500 transition"
                    >
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M5.25 7.5A2.25 2.25 0 017.5 5.25h9a2.25 2.25 0 012.25 2.25v9a2.25 2.25 0 01-2.25 2.25h-9a2.25 2.25 0 01-2.25-2.25v-9z" />
                        </svg>
                        Stop Session
                    </button>
                </form>
            </div>
        </div>

        <!-- Privacy & Compliance Banner -->
        <div
            x-show="state.status === 'active'"
            @if ($session->status !== 'active') style="display: none;" @endif
            class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900 flex items-center gap-2.5"
        >
            <svg class="h-5 w-5 text-emerald-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z" />
            </svg>
            <span class="font-medium">Employee has consented. This session is logged.</span>
        </div>

        <!-- Header Card -->
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-xs flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <div class="flex flex-wrap items-center gap-2.5">
                    <h1 class="text-lg font-bold text-slate-900">{{ $session->device?->name }} ({{ $session->device?->device_uid }})</h1>
                    <span
                        class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset"
                        :class="{
                            'bg-amber-50 text-amber-700 ring-amber-600/20': ['requested', 'awaiting_consent'].includes(state.status) || (state.status === 'active' && streamLabel() !== 'Viewing'),
                            'bg-emerald-50 text-emerald-700 ring-emerald-600/20': streamLabel() === 'Viewing',
                            'bg-rose-50 text-rose-700 ring-rose-600/20': state.status === 'denied' || state.status === 'failed',
                            'bg-orange-50 text-orange-700 ring-orange-600/20': state.status === 'expired',
                            'bg-slate-100 text-slate-700 ring-slate-600/20': state.status === 'ended',
                        }"
                        x-text="streamLabel()"
                    >{{ $session->status_label }}</span>
                </div>
                <p class="mt-1 text-sm text-slate-500">
                    Employee: <span class="font-medium text-slate-800">{{ $session->device?->employee?->name ?? 'Unassigned' }}</span>
                    • Requested by: <span class="font-medium text-slate-800">{{ $session->requester?->name ?? 'System' }}</span>
                </p>
            </div>

            <div class="text-xs text-slate-500 sm:text-right">
                <span class="block text-slate-400">First Frame</span>
                <span class="font-mono text-slate-700" x-text="state.first_frame_at_formatted || '—'">{{ $initialStatus['first_frame_at_formatted'] ?? '—' }}</span>
                <span class="mt-1 block text-slate-400">Last Frame</span>
                <span class="font-mono text-slate-700" x-text="state.last_frame_at_formatted || '—'">{{ $initialStatus['last_frame_at_formatted'] ?? '—' }}</span>
            </div>
        </div>

        <!-- Screen Frame Canvas / Status States -->
        <div class="rounded-xl border border-slate-200 bg-slate-950 overflow-hidden shadow-xs min-h-[420px] flex items-center justify-center relative">
            <img
                x-show="state.status === 'active' && frameSrc"
                :src="frameSrc"
                x-on:load="displayed = Boolean(frameSrc)"
                x-on:error="frameError()"
                alt="Live employee workstation view"
                class="w-full h-auto max-h-[75vh] object-contain mx-auto"
                style="display: none;"
            >

            <div
                x-show="state.status === 'active' && !frameSrc"
                class="p-10 text-center text-slate-300 space-y-2"
            >
                <p class="text-sm font-medium" x-text="streamLabel()">{{ $initialStatus['status_label'] }}</p>
                <p x-show="streamLabel() === 'Stream interrupted'" class="text-xs text-slate-400">
                    Check whether the device is online and its employee session is unlocked. Stop the session and request fresh approval if viewing does not recover.
                </p>
            </div>

            <div
                x-show="['requested', 'awaiting_consent'].includes(state.status)"
                @if ($session->status !== 'requested') style="display: none;" @endif
                class="p-10 text-center text-slate-200 space-y-3"
            >
                <div class="h-10 w-10 mx-auto rounded-full border-2 border-amber-400 border-t-transparent animate-spin"></div>
                <h2 class="text-base font-semibold">Waiting for the Windows agent to authorize viewing</h2>
                <p class="text-xs text-slate-400">Viewing begins when the Windows agent confirms employee approval.</p>
            </div>

            <div
                x-show="state.status === 'denied'"
                @if ($session->status !== 'denied') style="display: none;" @endif
                class="p-10 text-center text-rose-200 space-y-2"
            >
                <h2 class="text-base font-semibold">Screen Viewing Request Denied</h2>
                <p class="text-xs text-rose-300/80">The employee declined the screen viewing request.</p>
            </div>

            <div
                x-show="state.status === 'expired'"
                @if ($session->status !== 'expired') style="display: none;" @endif
                class="p-10 text-center text-amber-200 space-y-2"
            >
                <h2 class="text-base font-semibold">Request Expired</h2>
                <p class="text-xs text-amber-300/80">The Windows agent did not confirm approval before the request expired.</p>
            </div>

            <div
                x-show="state.status === 'ended' || state.status === 'failed'"
                @if (! in_array($session->status, ['ended', 'failed'])) style="display: none;" @endif
                class="p-10 text-center text-slate-200 space-y-2"
            >
                <h2 class="text-base font-semibold" x-text="state.status === 'failed' ? 'Screen viewing failed' : 'Session ended'">{{ $initialStatus['status_label'] }}</h2>
                <p class="text-xs text-slate-400" x-text="state.end_reason_label ? 'Reason: ' + state.end_reason_label : 'The screen viewing session has finished.'">
                    {{ $session->end_reason_label ? 'Reason: ' . $session->end_reason_label : 'The screen viewing session has finished.' }}
                </p>
            </div>
        </div>
    </div>

    <script>
        function screenSessionViewer(initialState, statusUrl, frameUrl, frameIntervalMs) {
            return {
                state: initialState,
                frameSrc: null,
                frameVersion: null,
                displayed: false,
                interrupted: false,
                statusTimer: null,
                frameTimer: null,
                statusRequest: null,
                frameRequest: null,
                disposed: false,
                isOpen() {
                    return ['requested', 'awaiting_consent', 'active'].includes(this.state.status);
                },
                streamLabel() {
                    if (this.state.status !== 'active') return this.state.status_label;
                    if (this.interrupted || this.state.stream_state === 'interrupted') return 'Stream interrupted';
                    return this.displayed ? 'Viewing' : 'Consent granted, waiting for first frame';
                },
                formatSeconds(sec) {
                    if (sec === null || sec === undefined) return '—';
                    const m = Math.floor(sec / 60);
                    const s = sec % 60;
                    return String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
                },
                clearFrame() {
                    if (this.frameSrc) URL.revokeObjectURL(this.frameSrc);
                    this.frameSrc = null;
                    this.frameVersion = null;
                    this.displayed = false;
                },
                async pollStatus() {
                    if (document.hidden || this.disposed || this.statusRequest) return;
                    const request = new AbortController();
                    this.statusRequest = request;
                    const timer = setTimeout(() => request.abort(), 5000);
                    try {
                        const res = await fetch(statusUrl, {
                            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            credentials: 'same-origin',
                            cache: 'no-store',
                            signal: request.signal,
                        });
                        if (!res.ok) throw new Error('Status unavailable');
                        const state = await res.json();
                        if (this.disposed) return;
                        this.state = state;
                        this.interrupted = false;
                        if (!this.isOpen()) {
                            this.stop();
                        } else if (state.stream_state !== 'streaming') {
                            this.frameRequest?.abort();
                            this.clearFrame();
                        } else {
                            void this.loadNextFrame();
                        }
                    } catch {
                        if (this.disposed) return;
                        this.interrupted = true;
                        this.frameRequest?.abort();
                        this.clearFrame();
                    } finally {
                        clearTimeout(timer);
                        this.statusRequest = null;
                    }
                },
                async loadNextFrame() {
                    if (document.hidden || this.disposed || this.interrupted || this.frameRequest ||
                        this.state.stream_state !== 'streaming' || !this.state.has_frame ||
                        this.frameVersion === this.state.frame_count) return;
                    const request = new AbortController();
                    this.frameRequest = request;
                    const wantedVersion = this.state.frame_count;
                    const timer = setTimeout(() => request.abort(), 5000);
                    try {
                        const res = await fetch(frameUrl, {
                            cache: 'no-store', credentials: 'same-origin', signal: request.signal,
                        });
                        if (!res.ok || !res.headers.get('content-type')?.startsWith('image/jpeg')) {
                            throw new Error('Frame unavailable');
                        }
                        const blob = await res.blob();
                        if (this.disposed || request.signal.aborted || this.state.stream_state !== 'streaming') return;
                        if (!blob.size) throw new Error('Empty frame');
                        if (this.frameSrc) URL.revokeObjectURL(this.frameSrc);
                        this.frameVersion = wantedVersion;
                        this.frameSrc = URL.createObjectURL(blob);
                    } catch {
                        if (!this.disposed && this.state.stream_state === 'streaming') {
                            this.interrupted = true;
                            this.clearFrame();
                        }
                    } finally {
                        clearTimeout(timer);
                        this.frameRequest = null;
                    }
                },
                frameError() {
                    this.interrupted = true;
                    this.clearFrame();
                },
                start() {
                    if (!this.isOpen()) return;
                    this.statusTimer = setInterval(() => this.pollStatus(), 2000);
                    this.frameTimer = setInterval(() => this.loadNextFrame(), Math.max(500, frameIntervalMs || 2000));
                    void this.pollStatus();
                },
                stop() {
                    this.disposed = true;
                    clearInterval(this.statusTimer);
                    clearInterval(this.frameTimer);
                    this.statusRequest?.abort();
                    this.frameRequest?.abort();
                    this.clearFrame();
                },
                destroy() {
                    this.stop();
                },
            };
        }
    </script>
</x-layouts.admin>
