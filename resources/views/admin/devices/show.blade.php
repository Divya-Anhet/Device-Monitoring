<x-layouts.admin :title="'Device ' . $device->device_uid . ' - ' . config('app.name')" headerTitle="Device Details">
    <div
        class="max-w-6xl mx-auto space-y-6"
        x-data="deviceLiveMonitor(@js($liveSnapshot), '{{ route('admin.devices.live', $device) }}')"
        x-init="startPolling()"
    >
        <!-- Top Navigation & Action Buttons -->
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <a href="{{ route('admin.devices.index') }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-slate-800 transition">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18" />
                </svg>
                Back to Device Inventory
            </a>

            <div class="flex flex-wrap items-center gap-2">
                @if (! $device->isRevoked())
                    @if ($device->isEnrolled())
                        <form
                            x-show="!live.admin_locked"
                            @if ($device->admin_locked) style="display: none;" @endif
                            method="POST"
                            action="{{ route('admin.devices.commands.store', $device) }}"
                            class="inline"
                        >
                            @csrf
                            <input type="hidden" name="type" value="lock">
                            <button
                                type="submit"
                                :disabled="!live.is_online"
                                :title="!live.is_online ? 'Device is offline. Commands cannot be queued until the device is online.' : 'Send Lock command to display fullscreen admin lock overlay'"
                                :class="!live.is_online ? 'opacity-50 cursor-not-allowed' : 'hover:bg-amber-100'"
                                class="inline-flex items-center gap-1.5 rounded-lg border border-amber-300 bg-amber-50 px-3.5 py-2 text-sm font-semibold text-amber-800 shadow-xs transition"
                                onclick="return confirm('Send remote Lock command to this device? A fullscreen admin lock overlay will block workstation access immediately.');"
                            >
                                <svg class="h-4 w-4 text-amber-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z" />
                                </svg>
                                Lock
                            </button>
                        </form>

                        <form
                            x-show="live.admin_locked"
                            @if (! $device->admin_locked) style="display: none;" @endif
                            method="POST"
                            action="{{ route('admin.devices.commands.store', $device) }}"
                            class="inline"
                        >
                            @csrf
                            <input type="hidden" name="type" value="unlock">
                            <button
                                type="submit"
                                :disabled="!live.is_online"
                                :title="!live.is_online ? 'Device is offline. Commands cannot be queued until the device is online.' : 'Unlock this device and dismiss the admin lock overlay'"
                                :class="!live.is_online ? 'opacity-50 cursor-not-allowed' : 'hover:bg-emerald-100'"
                                class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-300 bg-emerald-50 px-3.5 py-2 text-sm font-semibold text-emerald-800 shadow-xs transition"
                                onclick="return confirm('Unlock this device and remove the admin lock overlay?');"
                            >
                                <svg class="h-4 w-4 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 10.5V6.75a4.5 4.5 0 119 0v3.75M3.75 21.75h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H3.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z" />
                                </svg>
                                Unlock
                            </button>
                        </form>

                        <button
                            type="button"
                            @click="if (live.is_online && live.restart_available) restartModal = true"
                            :disabled="!live.is_online || !live.restart_available"
                            :title="!live.is_online ? 'Device is offline.' : (!live.restart_available ? 'Android remote restart requires Device Owner provisioning and an updated agent.' : 'Restart this device')"
                            :class="!live.is_online || !live.restart_available ? 'opacity-50 cursor-not-allowed' : 'hover:bg-indigo-100'"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3.5 py-2 text-sm font-semibold text-indigo-800 shadow-xs transition"
                        >
                            <svg class="h-4 w-4 text-indigo-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99" />
                            </svg>
                            Restart
                        </button>

                        @if (config('monitoring.wipe.enabled', false) && auth()->user()?->isSuperAdmin())
                            <button
                                type="button"
                                @click="if (live.is_online) wipeModal = true"
                                :disabled="!live.is_online"
                                :class="!live.is_online ? 'opacity-50 cursor-not-allowed' : 'hover:bg-rose-100'"
                                class="inline-flex items-center gap-1.5 rounded-lg border border-rose-300 bg-rose-50 px-3.5 py-2 text-sm font-semibold text-rose-800 shadow-xs transition"
                            >
                                Wipe Device
                            </button>
                        @endif

                        @if (isset($managedApps) && $managedApps->isNotEmpty())
                            <form method="POST" action="{{ route('admin.devices.commands.store', $device) }}" class="inline-flex items-center gap-1.5">
                                @csrf
                                <select name="managed_app_id" required class="rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-xs text-slate-700">
                                    @foreach ($managedApps as $mApp)
                                        <option value="{{ $mApp->id }}">{{ $mApp->name }} ({{ $mApp->version }})</option>
                                    @endforeach
                                </select>
                                <button type="submit" name="type" value="install_app" :disabled="!live.is_online" class="rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 text-xs font-semibold text-emerald-800 hover:bg-emerald-100 disabled:opacity-50">Install App</button>
                                <button type="submit" name="type" value="uninstall_app" :disabled="!live.is_online" onclick="return confirm('Uninstall selected managed app from this device?');" class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-800 hover:bg-amber-100 disabled:opacity-50">Uninstall App</button>
                            </form>
                        @endif

                            <form method="POST" action="{{ route('admin.devices.screen-sessions.store', $device) }}" class="inline-flex items-center gap-2">
                                @csrf
                                <input type="hidden" name="requires_consent" value="1">
                                @if ($device->platform !== 'android' && auth()->user()?->isSuperAdmin())
                                    <label class="inline-flex items-center gap-1.5 text-xs text-slate-600 cursor-pointer select-none" title="Start screen viewing without showing the employee consent prompt">
                                        <input type="checkbox" name="requires_consent" value="0" class="rounded border-slate-300 text-sky-600 focus:ring-sky-500">
                                        <span>Skip consent</span>
                                    </label>
                                @endif
                                <button
                                    type="submit"
                                    :disabled="!live.screen_view_available || !live.is_online || live.admin_locked || (live.screen_session && ['requested', 'awaiting_consent', 'active'].includes(live.screen_session.status))"
                                    :title="!live.is_online
                                        ? 'Device is offline. Screen viewing requires an online device.'
                                        : (!live.screen_view_available
                                            ? 'Android agent readiness and employee enrollment consent are required.'
                                            : (live.admin_locked
                                            ? 'Device is currently locked by an administrator.'
                                            : ((live.screen_session && ['requested', 'awaiting_consent', 'active'].includes(live.screen_session.status))
                                                ? 'A screen viewing session is already pending or active.'
                                                : 'Request view-only screen access with employee consent')))"
                                    :class="(!live.screen_view_available || !live.is_online || live.admin_locked || (live.screen_session && ['requested', 'awaiting_consent', 'active'].includes(live.screen_session.status))) ? 'opacity-50 cursor-not-allowed' : 'hover:bg-sky-100'"
                                    class="inline-flex items-center gap-1.5 rounded-lg border border-sky-200 bg-sky-50 px-3.5 py-2 text-sm font-semibold text-sky-800 shadow-xs transition"
                                    onclick="return confirm('Request view-only screen access? The employee will see a consent prompt before sharing.');"
                                >
                                    <svg class="h-4 w-4 text-sky-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z" />
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                    </svg>
                                    Request Screen View
                                </button>
                                @if ($device->platform === 'android')
                                    <span class="text-xs text-slate-600">Requires employee consent</span>
                                @endif
                            </form>

                        @if ($device->platform === 'android')
                            @if (config('monitoring.remote_support.enabled'))
                                <a href="{{ route('admin.devices.remote-support', $device) }}" class="rounded-xl border border-violet-200 bg-violet-50 px-3.5 py-2 text-sm font-semibold text-violet-800 hover:bg-violet-100">
                                    Start Remote Support
                                </a>
                            @else
                                <button type="button" disabled title="Attended RustDesk support is disabled on this server" class="rounded-xl border border-violet-200 px-3.5 py-2 text-sm font-semibold text-violet-500 opacity-60">
                                    Start Remote Support
                                </button>
                            @endif
                        @elseif ($device->platform === 'windows')
                            <div class="inline-flex items-center gap-2">
                                <!-- Default / Disabled Start Remote Support button -->
                                <button
                                    type="button"
                                    x-show="!live.remote_session || !['requested', 'awaiting_approval', 'active'].includes(live.remote_session.status)"
                                    @click="startRemoteSession()"
                                    :disabled="remoteLoading || !live.remote_control_available || !live.is_online || live.admin_locked"
                                    :title="!live.remote_control_available
                                        ? 'Not available (RustDesk or AccessibilityService is not ready)'
                                        : (!live.is_online
                                            ? 'Device is offline. Remote control requires an online device.'
                                            : (live.admin_locked
                                                ? 'Device is currently locked by an administrator.'
                                                : 'Start Remote Support (employee must approve)'))"
                                    :class="(remoteLoading || !live.remote_control_available || !live.is_online || live.admin_locked) ? 'opacity-50 cursor-not-allowed' : 'hover:bg-violet-100'"
                                    class="inline-flex items-center gap-1.5 rounded-lg border border-violet-200 bg-violet-50 px-3.5 py-2 text-sm font-semibold text-violet-800 shadow-xs transition"
                                >
                                    <svg class="h-4 w-4 text-violet-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 01-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0115 18.257V17.25m6-12V15a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 15V5.25m18 0A2.25 2.25 0 0018.75 3H5.25A2.25 2.25 0 003 5.25m18 0V12a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 12V5.25" />
                                    </svg>
                                    <span x-text="remoteLoading ? 'Requesting...' : 'Start Remote Support'">Start Remote Support</span>
                                </button>

                                <!-- Waiting for approval state -->
                                <span
                                    x-show="live.remote_session && ['requested', 'awaiting_approval'].includes(live.remote_session.status)"
                                    x-cloak
                                    class="inline-flex items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3.5 py-2 text-sm font-semibold text-amber-800"
                                >
                                    <span class="h-2 w-2 rounded-full bg-amber-500 animate-pulse"></span>
                                    <span>Waiting for approval...</span>
                                    <button type="button" @click="endRemoteSession()" class="ml-1 text-xs underline text-amber-900 hover:text-rose-700">Cancel</button>
                                </span>

                                <!-- Active state: Connect button showing RustDesk ID + End -->
                                <div
                                    x-show="live.remote_session && live.remote_session.status === 'active'"
                                    x-cloak
                                    class="inline-flex items-center gap-1.5"
                                >
                                    <button
                                        type="button"
                                        @click="connectRustDesk()"
                                        class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-300 bg-emerald-600 px-3.5 py-2 text-sm font-semibold text-white hover:bg-emerald-700 shadow-xs transition"
                                        title="Copy connection info and open RustDesk client"
                                    >
                                        <span>Connect</span>
                                        <span class="font-mono text-xs bg-emerald-800/40 px-1.5 py-0.5 rounded" x-text="live.remote_session?.rustdesk_id || ''"></span>
                                    </button>
                                    <button
                                        type="button"
                                        @click="endRemoteSession()"
                                        class="inline-flex items-center rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-100 transition"
                                    >
                                        End
                                    </button>
                                    <span x-show="remoteCopied" x-cloak class="text-xs font-medium text-emerald-700">Copied!</span>
                                </div>

                                <!-- Terminal states: Denied / Timed out / Failed -->
                                <span
                                    x-show="live.remote_session && ['denied', 'timeout', 'failed'].includes(live.remote_session.status)"
                                    x-cloak
                                    class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset bg-rose-50 text-rose-700 ring-rose-600/20"
                                    x-text="live.remote_session?.status === 'denied' ? 'Denied' : (live.remote_session?.status === 'timeout' ? 'Timed out' : 'Failed')"
                                ></span>
                                <span x-show="remoteError" x-cloak class="text-xs text-rose-600" x-text="remoteError"></span>

                                @if (config('monitoring.remote_support.enabled'))
                                    <a href="{{ route('admin.devices.remote-support', $device) }}" class="text-sm font-semibold text-indigo-700">
                                        Remote Support setup and history
                                    </a>
                                @endif
                            </div>
                        @endif

                        <button
                            type="button"
                            @click="offlineUnlockModal = true; unlockChallenge = ''; unlockCodeResult = null; unlockCodeError = null"
                            title="Generate an 8-digit HMAC offline unlock response code from the device's challenge"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-slate-50 px-3.5 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-100 shadow-xs transition"
                        >
                            <svg class="h-4 w-4 text-slate-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 5.25a3 3 0 013 3m3 0a6 6 0 01-7.029 5.912c-.563-.097-1.159.026-1.563.43L10.5 17.25H8.25v2.25H6v2.25H2.25v-2.818c0-.597.237-1.17.659-1.591l6.499-6.499c.404-.404.527-1 .43-1.563A6 6 0 1121.75 8.25z" />
                            </svg>
                            Offline Unlock Code
                        </button>

                        <span
                            x-show="live.screen_session"
                            @if (empty($liveSnapshot['screen_session'])) style="display: none;" @endif
                            class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset"
                            :class="{
                                'bg-amber-50 text-amber-800 ring-amber-600/20': ['requested', 'awaiting_consent'].includes(live.screen_session?.status),
                                'bg-emerald-50 text-emerald-800 ring-emerald-600/20': live.screen_session?.status === 'active',
                                'bg-rose-50 text-rose-800 ring-rose-600/20': live.screen_session?.status === 'denied',
                                'bg-orange-50 text-orange-800 ring-orange-600/20': live.screen_session?.status === 'expired',
                            }"
                        >
                            <span x-text="live.screen_session?.status_label || ''">{{ $liveSnapshot['screen_session']['status_label'] ?? '' }}</span>
                            <a
                                x-show="live.screen_session && ['requested', 'awaiting_consent', 'active'].includes(live.screen_session.status) && live.screen_session.viewer_url"
                                @if (empty($liveSnapshot['screen_session']) || ! in_array($liveSnapshot['screen_session']['status'] ?? '', ['requested', 'awaiting_consent', 'active'], true)) style="display: none;" @endif
                                :href="live.screen_session?.viewer_url || '#'"
                                href="{{ $liveSnapshot['screen_session']['viewer_url'] ?? '#' }}"
                                class="underline font-bold ml-1"
                            >Open Viewer</a>
                        </span>

                        <div
                            x-show="live.latest_command"
                            @if (empty($liveSnapshot['latest_command'])) style="display: none;" @endif
                            class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs text-slate-600 shadow-xs"
                        >
                            <span class="text-slate-400">Last command:</span>
                            <span class="font-semibold text-slate-800" x-text="live.latest_command?.type_label || ''">{{ $liveSnapshot['latest_command']['type_label'] ?? '' }}</span>
                            <span
                                class="inline-flex items-center rounded-md px-1.5 py-0.5 text-[11px] font-semibold ring-1 ring-inset capitalize"
                                :class="{
                                    'bg-amber-50 text-amber-700 ring-amber-600/20': live.latest_command?.status === 'pending',
                                    'bg-blue-50 text-blue-700 ring-blue-600/20': live.latest_command?.status === 'sent',
                                    'bg-emerald-50 text-emerald-700 ring-emerald-600/20': live.latest_command?.status === 'success',
                                    'bg-rose-50 text-rose-700 ring-rose-600/20': live.latest_command?.status === 'failed',
                                }"
                                x-text="live.latest_command?.status ? live.latest_command.status.charAt(0).toUpperCase() + live.latest_command.status.slice(1) : ''"
                            >{{ isset($liveSnapshot['latest_command']['status']) ? ucfirst($liveSnapshot['latest_command']['status']) : '' }}</span>
                        </div>
                    @endif

                    <button
                        type="button"
                        @click="reassignModal = true"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 shadow-xs transition"
                    >
                        <svg class="h-4 w-4 text-slate-500" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 21L3 16.5m0 0L7.5 12M3 16.5h13.5m0-13.5L21 7.5m0 0L16.5 12M21 7.5H7.5" />
                        </svg>
                        Reassign Employee
                    </button>

                    <form method="POST" action="{{ route('admin.devices.reset-enrollment', $device) }}" onsubmit="return confirm('Reset enrollment for this device? Current agent tokens and offline unlock secrets will be invalidated immediately.');" class="inline">
                        @csrf
                        <button
                            type="submit"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-amber-200 bg-amber-50 px-3.5 py-2 text-sm font-medium text-amber-800 hover:bg-amber-100 shadow-xs transition"
                        >
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99" />
                            </svg>
                            Reset Enrollment
                        </button>
                    </form>

                    <form method="POST" action="{{ route('admin.devices.revoke', $device) }}" onsubmit="return confirm('Revoke this device enrollment? Client agent access and all future telemetry will be immediately terminated.');" class="inline">
                        @csrf
                        <button
                            type="submit"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2 text-sm font-medium text-rose-700 hover:bg-rose-100 shadow-xs transition"
                        >
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636" />
                            </svg>
                            Revoke Device Access
                        </button>
                    </form>
                @else
                    <form method="POST" action="{{ route('admin.devices.reset-enrollment', $device) }}" onsubmit="return confirm('Generate a new enrollment token to re-enroll this revoked device on its existing record?');" class="inline">
                        @csrf
                        <button
                            type="submit"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-amber-200 bg-amber-50 px-3.5 py-2 text-sm font-medium text-amber-800 hover:bg-amber-100 shadow-xs transition"
                        >
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99" />
                            </svg>
                            Re-enroll Device
                        </button>
                    </form>
                @endif
            </div>
        </div>

        <!-- Consent & Tamper Protection Status Bar -->
        @if ($device->isEnrolled())
            <div class="flex flex-wrap items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs shadow-xs">
                <span class="font-semibold text-slate-600">Security &amp; Consent:</span>
                <span
                    class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 font-semibold ring-1 ring-inset"
                    :class="live.tamper_protection === 'full' ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : 'bg-amber-50 text-amber-800 ring-amber-600/20'"
                >
                    Tamper Protection: <span class="capitalize" x-text="live.tamper_protection || 'limited'"></span>
                </span>
                @if ($device->platform === 'android')
                    <span
                        x-show="!live.device_owner"
                        x-cloak
                        class="text-amber-700 font-medium"
                    >
                        Warning: Device Owner not active (limited tamper protection)
                    </span>
                @endif
                @if ($device->platform === 'windows')
                    <span
                        class="inline-flex items-center rounded-full px-2.5 py-0.5 font-semibold ring-1 ring-inset"
                        :class="live.extension_policy_enforced ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : 'bg-slate-100 text-slate-600 ring-slate-500/20'"
                    >
                        Extension Policy: <span x-text="live.extension_policy_enforced ? 'Enforced' : 'Not Enforced'"></span>
                    </span>
                @endif
                <span
                    class="inline-flex items-center rounded-full px-2.5 py-0.5 font-semibold ring-1 ring-inset"
                    :class="live.consent_valid ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : 'bg-amber-50 text-amber-800 ring-amber-600/20'"
                >
                    Remote Consent: <span x-text="live.consent_valid ? 'Valid (One-Time)' : 'Per-Session Approval'"></span>
                </span>
            </div>
        @endif

        @if ($androidManagement || $canAuthorizeAndroid)
            <section class="rounded-xl border border-slate-200 bg-white px-5 py-4">
                <h2 class="text-sm font-semibold text-slate-900">Android management</h2>
                <p class="mt-1 text-sm text-slate-600">
                    {{ $androidManagement ? ucfirst(str_replace('_', ' ', $androidManagement->state)) : 'Standard Monitoring' }}
                    @if (isset($androidManagement->capabilities['device_owner']))
                        &middot; Last reported Device Owner {{ $androidManagement->capabilities['device_owner'] ? 'Yes' : 'No' }}
                    @endif
                </p>
                <a href="{{ route('admin.devices.android-management', $device) }}" class="mt-2 inline-flex text-sm font-semibold text-indigo-700">
                    {{ $androidManagement ? 'Android management enrollment' : 'Authorize Android management' }}
                </a>
            </section>
        @endif

        <!-- One-Time Token Generation Banner -->
        @if (session('plain_enrollment_token'))
            <div class="rounded-xl bg-gradient-to-r from-indigo-900 to-slate-900 text-white p-6 shadow-lg border border-indigo-700">
                <div class="flex items-start gap-4">
                    <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-indigo-600/50 text-indigo-200 border border-indigo-400/30 shrink-0">
                        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 5.25a3 3 0 013 3m3 0a6 6 0 01-7.029 5.912c-.563-.097-1.159.026-1.563.43L10.5 17.25H8.25v2.25H6v2.25H2.25v-2.818c0-.597.237-1.17.659-1.591l6.499-6.499c.404-.404.527-1 .43-1.563A6 6 0 1121.75 8.25z" />
                        </svg>
                    </div>
                    <div class="flex-1">
                        <h2 class="text-base font-bold text-white">Enrollment Credentials Generated (One-Time View)</h2>
                        <p class="mt-1 text-xs text-slate-300">
                            Deliver this enrollment token to the user or IT administrator configuring the client device agent. For security reasons, this token is stored hashed and will never be displayed again.
                        </p>

                        <div class="mt-4 flex flex-col sm:flex-row sm:items-center gap-3">
                            <div class="inline-flex items-center gap-3 rounded-lg bg-slate-950 px-4 py-2.5 font-mono text-base font-bold tracking-widest text-emerald-400 border border-slate-700 shadow-inner">
                                <span>{{ session('plain_enrollment_token') }}</span>
                            </div>
                            <span class="text-xs text-amber-300">
                                ⏳ Expires in 48 hours
                            </span>
                        </div>

                        @if ($device->platform === 'android' && config('monitoring.android.show_provisioning_qr', false) && ! ($androidManagement?->isStandardMonitoring() ?? false))
                            <div class="mt-5 flex flex-col sm:flex-row sm:items-center gap-4 rounded-xl bg-slate-950/60 p-4 border border-indigo-500/30">
                                <div class="inline-flex items-center justify-center rounded-lg bg-white p-3 shrink-0">
                                    {!! \SimpleSoftwareIO\QrCode\Facades\QrCode::size(220)->generate(app(\App\Services\AndroidProvisioningService::class)->json(session('plain_enrollment_token'))) !!}
                                </div>
                                <div class="space-y-1.5 text-xs text-slate-300">
                                    <p class="font-semibold text-white text-sm">Android Enterprise Provisioning QR</p>
                                    <p>Scan on the factory-reset device welcome screen (tap 6x) to provision automatically.</p>
                                    @if (! config('monitoring.android.apk_url') || ! config('monitoring.android.signature_checksum'))
                                        <p class="text-amber-300">
                                            Note: Set <code>ANDROID_AGENT_APK_URL</code> and <code>ANDROID_AGENT_SIGNATURE_CHECKSUM</code> in <code>.env</code> for zero-touch APK download.
                                        </p>
                                    @endif
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        @endif

        <!-- Profile Hero Header -->
        <div class="rounded-xl bg-white p-6 shadow-xs border border-slate-200">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div class="flex items-center gap-4">
                    <div class="flex h-16 w-16 shrink-0 items-center justify-center rounded-2xl {{ $device->platform === 'windows' ? 'bg-sky-50 text-sky-600 border border-sky-100' : 'bg-emerald-50 text-emerald-600 border border-emerald-100' }}">
                        @if ($device->platform === 'windows')
                            <svg class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 01-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0115 18.257V17.25m6-12V15a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 15V5.25m18 0A2.25 2.25 0 0018.75 3H5.25A2.25 2.25 0 003 5.25m18 0H3" />
                            </svg>
                        @else
                            <svg class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z" />
                            </svg>
                        @endif
                    </div>
                    <div>
                        <div class="flex flex-wrap items-center gap-2.5">
                            <h1 class="text-2xl font-bold tracking-tight text-slate-900">{{ $device->name }}</h1>
                            @if ($device->isEnrolled())
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-medium text-emerald-700 ring-1 ring-inset ring-emerald-600/20">
                                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                    Enrolled
                                </span>
                            @elseif ($device->isPending())
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-medium text-amber-700 ring-1 ring-inset ring-amber-600/20">
                                    <span class="h-1.5 w-1.5 rounded-full bg-amber-400 animate-pulse"></span>
                                    Pending Setup
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-rose-50 px-2.5 py-0.5 text-xs font-medium text-rose-700 ring-1 ring-inset ring-rose-600/20">
                                    <span class="h-1.5 w-1.5 rounded-full bg-rose-400"></span>
                                    Revoked
                                </span>
                            @endif

                            <span
                                x-show="live.admin_locked"
                                @if (! $device->admin_locked) style="display: none;" @endif
                                class="inline-flex items-center gap-1.5 rounded-full bg-rose-100 px-2.5 py-0.5 text-xs font-semibold text-rose-800 ring-1 ring-inset ring-rose-600/30"
                            >
                                <span class="h-1.5 w-1.5 rounded-full bg-rose-600"></span>
                                <span
                                    x-text="'Locked by ' + (live.admin_locked_by_name || 'Admin') + (live.admin_locked_at_formatted ? ' on ' + live.admin_locked_at_formatted : '')"
                                >
                                    Locked by {{ $device->adminLocker?->name ?: 'Admin' }}{{ $device->admin_locked_at ? ' on ' . $device->admin_locked_at->copy()->timezone(config('app.timezone'))->format('M d, Y H:i') : '' }}
                                </span>
                            </span>
                        </div>
                        <p class="text-sm text-slate-500 mt-1">
                            Platform: <span class="text-slate-800 font-semibold capitalize">{{ $device->platform }}</span>
                            @if ($device->model)
                                • <span class="text-slate-700 font-medium">Model: {{ $device->model }}</span>
                            @endif
                            @if ($device->os_name)
                                • <span class="text-slate-700">{{ $device->os_name }} ({{ $device->os_version }})</span>
                            @endif
                        </p>
                    </div>
                </div>

                <div class="sm:text-right">
                    <span class="text-xs uppercase tracking-wider text-slate-400 font-semibold block">Device UID</span>
                    <span class="font-mono text-lg font-bold text-slate-900 block mt-0.5">{{ $device->device_uid }}</span>
                </div>
            </div>
        </div>

        <!-- Hardware Telemetry Metric Cards (Battery, RAM, Storage, Heartbeat) -->
        <div>
            <div class="flex items-center justify-between mb-3">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-slate-400">Live Status</h2>
            </div>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <!-- Connectivity / Heartbeat Card -->
                <div class="rounded-xl bg-white p-5 shadow-xs border border-slate-200">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-medium text-slate-500 uppercase tracking-wider">Connectivity</span>
                        <div
                            class="flex h-8 w-8 items-center justify-center rounded-lg"
                            :class="live.is_online ? 'bg-emerald-50 text-emerald-600' : 'bg-slate-100 text-slate-500'"
                        >
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.111 16.404a5.5 5.5 0 017.778 0M12 20h.01m-7.08-7.071c3.904-3.905 10.236-3.905 14.141 0M1.394 9.393c5.857-5.857 15.355-5.857 21.213 0" />
                            </svg>
                        </div>
                    </div>
                    <div class="mt-3">
                        <div x-show="live.is_online" @if (! $device->isOnline()) style="display: none;" @endif>
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="inline-flex items-center gap-1.5 text-base font-bold text-emerald-600">
                                    <span class="h-2 w-2 rounded-full bg-emerald-500 animate-ping"></span>
                                    Online
                                </span>
                                <span
                                    x-show="live.locked_state || live.admin_locked"
                                    @if (! ($device->locked_state || $device->admin_locked)) style="display: none;" @endif
                                    class="inline-flex items-center rounded-full bg-orange-100 px-2 py-0.5 text-xs font-semibold text-orange-700 ring-1 ring-inset ring-orange-600/20"
                                >
                                    Locked
                                </span>
                            </div>
                            <p class="mt-1 text-xs text-slate-500" x-text="'Active (seen ' + (live.last_seen_human || 'just now') + ')'">
                                Active (seen {{ $device->last_seen_at?->diffForHumans() }})
                            </p>
                        </div>
                        <div x-show="!live.is_online && live.last_seen_human" @if ($device->isOnline() || ! $device->last_seen_at) style="display: none;" @endif>
                            <span class="inline-flex items-center gap-1.5 text-base font-bold text-slate-700">
                                <span class="h-2 w-2 rounded-full bg-slate-400"></span>
                                Offline
                            </span>
                            <p class="mt-1 text-xs text-slate-500" x-text="'Last seen ' + live.last_seen_human">
                                Last seen {{ $device->last_seen_at?->diffForHumans() }}
                            </p>
                            <span
                                x-show="live.is_long_offline"
                                @if (! $device->isLongOffline()) style="display: none;" @endif
                                class="mt-1.5 inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-800 ring-1 ring-inset ring-amber-600/20"
                            >
                                Offline over {{ max(1, (int) config('monitoring.long_offline_hours', 24)) }}h (check device)
                            </span>
                        </div>
                        <div x-show="!live.is_online && !live.last_seen_human" @if ($device->isOnline() || $device->last_seen_at) style="display: none;" @endif>
                            <span class="text-sm font-semibold text-slate-400">Never Connected</span>
                            <p class="mt-1 text-xs text-slate-400">Awaiting initial handshake</p>
                        </div>
                    </div>
                </div>

                <!-- Battery Level Card -->
                <div class="rounded-xl bg-white p-5 shadow-xs border border-slate-200">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-medium text-slate-500 uppercase tracking-wider">Battery</span>
                        <div class="flex h-8 w-8 items-center justify-center rounded-lg bg-slate-100 text-slate-600">
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7h12a2 2 0 012 2v6a2 2 0 01-2 2H4a2 2 0 01-2-2V9a2 2 0 012-2zm16 4h1a1 1 0 011 1v2a1 1 0 01-1 1h-1v-4z" />
                            </svg>
                        </div>
                    </div>
                    <div class="mt-3">
                        <div x-show="live.battery && live.battery.level !== null && live.battery.level !== undefined" @if (is_null($device->battery_level)) style="display: none;" @endif>
                            <span class="text-xl font-bold text-slate-900" x-text="(live.battery?.level ?? '') + '%'">{{ ! is_null($device->battery_level) ? $device->battery_level . '%' : '' }}</span>
                            <span class="text-xs text-slate-500 ml-1" x-text="'(' + (live.battery?.status || 'Normal') + ')'">({{ $device->battery_status ?: 'Normal' }})</span>
                            <div class="mt-2 h-1.5 w-full rounded-full bg-slate-100 overflow-hidden">
                                <div
                                    class="h-full rounded-full {{ ($device->battery_level ?? 0) > 20 ? 'bg-emerald-500' : 'bg-rose-500' }}"
                                    :class="(live.battery?.level ?? 0) > 20 ? 'bg-emerald-500' : 'bg-rose-500'"
                                    style="width: {{ $device->battery_level ?? 0 }}%"
                                    :style="'width: ' + (live.battery?.level ?? 0) + '%'"
                                ></div>
                            </div>
                        </div>
                        <div x-show="!live.battery || live.battery.level === null || live.battery.level === undefined" @if (! is_null($device->battery_level)) style="display: none;" @endif>
                            <span class="text-sm font-medium text-slate-400 italic block">Not reported</span>
                            <p class="mt-1 text-[11px] text-slate-400">Awaiting agent hardware telemetry</p>
                        </div>
                    </div>
                </div>

                <!-- RAM Card -->
                <div class="rounded-xl bg-white p-5 shadow-xs border border-slate-200">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-medium text-slate-500 uppercase tracking-wider">Memory (RAM)</span>
                        <div class="flex h-8 w-8 items-center justify-center rounded-lg bg-slate-100 text-slate-600">
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 3v2m6-2v2M9 19v2m6-2v2M5 9H3m2 6H3m18-6h-2m2 6h-2M7 19h10a2 2 0 002-2V7a2 2 0 00-2-2H7a2 2 0 00-2 2v10a2 2 0 002 2zM9 9h6v6H9V9z" />
                            </svg>
                        </div>
                    </div>
                    <div class="mt-3">
                        <div x-show="live.ram && live.ram.total" @if (! $device->ram_total) style="display: none;" @endif>
                            <div class="flex items-baseline justify-between">
                                <span class="text-base font-bold text-slate-900" x-text="live.ram?.used || '—'">{{ $device->ram_used ?: '—' }}</span>
                                <span class="text-xs text-slate-500" x-text="'of ' + (live.ram?.total || '')">of {{ $device->ram_total }}</span>
                            </div>
                            <p class="mt-1 text-[11px] text-slate-500">System Physical Memory</p>
                        </div>
                        <div x-show="!live.ram || !live.ram.total" @if ($device->ram_total) style="display: none;" @endif>
                            <span class="text-sm font-medium text-slate-400 italic block">Not reported</span>
                            <p class="mt-1 text-[11px] text-slate-400">Awaiting agent hardware telemetry</p>
                        </div>
                    </div>
                </div>

                <!-- Storage Card -->
                <div class="rounded-xl bg-white p-5 shadow-xs border border-slate-200">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-medium text-slate-500 uppercase tracking-wider">Storage</span>
                        <div class="flex h-8 w-8 items-center justify-center rounded-lg bg-slate-100 text-slate-600">
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4m0 5c0 2.21-3.582 4-8 4s-8-1.79-8-4" />
                            </svg>
                        </div>
                    </div>
                    <div class="mt-3">
                        <div x-show="live.storage && live.storage.total" @if (! $device->storage_total) style="display: none;" @endif>
                            <div class="flex items-baseline justify-between">
                                <span class="text-base font-bold text-slate-900" x-text="live.storage?.used || '—'">{{ $device->storage_used ?: '—' }}</span>
                                <span class="text-xs text-slate-500" x-text="'of ' + (live.storage?.total || '')">of {{ $device->storage_total }}</span>
                            </div>
                            <p class="mt-1 text-[11px] text-slate-500">Primary Disk Space</p>
                        </div>
                        <div x-show="!live.storage || !live.storage.total" @if ($device->storage_total) style="display: none;" @endif>
                            <span class="text-sm font-medium text-slate-400 italic block">Not reported</span>
                            <p class="mt-1 text-[11px] text-slate-400">Awaiting agent hardware telemetry</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Current / Last Activity Card -->
        <div class="rounded-xl bg-white p-5 shadow-xs border border-slate-200">
            <div class="flex items-center justify-between mb-3">
                <div class="flex items-center gap-2">
                    <span
                        class="text-xs font-semibold uppercase tracking-wider text-slate-500"
                        x-text="live.is_online ? 'Current Activity' : 'Last Activity'"
                    >{{ $device->isOnline() ? 'Current Activity' : 'Last Activity' }}</span>
                    <span
                        x-show="live.is_online && live.current_app"
                        @if (! ($device->isOnline() && $liveSnapshot['current_app'])) style="display: none;" @endif
                        class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset"
                        :class="live.current_app?.status === 'Idle' ? 'bg-amber-50 text-amber-700 ring-amber-600/20' : 'bg-emerald-50 text-emerald-700 ring-emerald-600/20'"
                        x-text="live.current_app?.status || ''"
                    >{{ $device->isOnline() ? ($liveSnapshot['current_app']['status'] ?? '') : '' }}</span>
                </div>
                <span
                    x-show="live.is_online && live.current_app && live.current_app.started_at_formatted"
                    @if (! ($device->isOnline() && ! empty($liveSnapshot['current_app']['started_at_formatted']))) style="display: none;" @endif
                    class="text-xs text-slate-400"
                    x-text="'Started ' + (live.current_app?.started_at_formatted || '') + (live.current_app?.started_at_human ? ' (' + live.current_app.started_at_human + ')' : '')"
                >
                    @if ($device->isOnline() && ! empty($liveSnapshot['current_app']['started_at_formatted']))
                        Started {{ $liveSnapshot['current_app']['started_at_formatted'] }} ({{ $liveSnapshot['current_app']['started_at_human'] ?? '' }})
                    @endif
                </span>
                <span
                    x-show="!live.is_online"
                    @if ($device->isOnline()) style="display: none;" @endif
                    class="text-xs text-slate-400"
                    x-text="live.last_seen_human ? 'Last seen ' + live.last_seen_human : 'Never connected'"
                >
                    @if (! $device->isOnline())
                        {{ $device->last_seen_at ? 'Last seen ' . $device->last_seen_at->diffForHumans() : 'Never connected' }}
                    @endif
                </span>
            </div>

            <div
                x-show="live.current_app"
                @if (! $liveSnapshot['current_app']) style="display: none;" @endif
                class="grid grid-cols-1 gap-4 sm:grid-cols-2"
            >
                <div>
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Current Application</p>
                    <p class="mt-0.5 text-base font-bold text-slate-900" x-text="live.current_app?.app_name || ''">{{ $liveSnapshot['current_app']['app_name'] ?? '' }}</p>
                </div>
                <div>
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Window Title</p>
                    <p class="mt-0.5 text-sm text-slate-700 truncate" x-text="live.current_app?.window_title || '—'" :title="live.current_app?.window_title || ''">{{ $liveSnapshot['current_app']['window_title'] ?? '—' }}</p>
                </div>
            </div>

            <p x-show="!live.current_app" @if ($liveSnapshot['current_app']) style="display: none;" @endif class="text-sm font-medium text-slate-400 italic">{{ $device->platform === 'windows' ? 'No recent foreground activity' : 'No activity yet' }}</p>
        </div>

        <!-- Details Grid: Specs & Employee -->
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <!-- Hardware Specifications (Span 2) -->
            <div class="lg:col-span-2 space-y-6">
                <div class="rounded-xl bg-white shadow-xs border border-slate-200 overflow-hidden">
                    <div class="border-b border-slate-200 px-6 py-4">
                        <h2 class="text-base font-semibold text-slate-900">Device Details</h2>
                    </div>

                    <div class="px-6 py-5">
                        <dl class="grid grid-cols-1 gap-y-4 gap-x-6 sm:grid-cols-2 text-sm">
                            <div class="pb-3 border-b border-slate-100">
                                <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Target Platform</dt>
                                <dd class="mt-1 font-medium text-slate-900 capitalize">{{ $device->platform }}</dd>
                            </div>

                            <div class="pb-3 border-b border-slate-100">
                                <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Hardware Model</dt>
                                <dd class="mt-1 font-medium text-slate-900">{{ $device->model ?: 'Awaiting telemetry' }}</dd>
                            </div>

                            <div class="pb-3 border-b border-slate-100">
                                <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Operating System</dt>
                                <dd class="mt-1 font-medium text-slate-900">
                                    {{ $device->os_name ? $device->os_name . ($device->os_version ? ' (' . $device->os_version . ')' : '') : 'Awaiting telemetry' }}
                                </dd>
                            </div>

                            <div class="pb-3 border-b border-slate-100">
                                <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Endpoint IP Address</dt>
                                <dd class="mt-1 font-mono text-slate-900">{{ $device->ip_address ?: 'Awaiting connection' }}</dd>
                            </div>

                            @php
                                $zoneName = $device->assignedZone?->name ?? $device->zone;
                                $locationName = $device->assignedLocation?->name ?? $device->location;
                            @endphp
                            <div class="pb-3 border-b border-slate-100">
                                <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Zone</dt>
                                <dd class="mt-1 break-words font-medium text-slate-900">{{ filled($zoneName) ? $zoneName : 'Unassigned' }}</dd>
                            </div>

                            <div class="pb-3 border-b border-slate-100">
                                <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Location</dt>
                                <dd class="mt-1 break-words font-medium text-slate-900">{{ filled($locationName) ? $locationName : 'Unassigned' }}</dd>
                            </div>

                            <div class="pt-3 sm:border-t sm:border-slate-100">
                                <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Asset Code</dt>
                                <dd class="mt-1 font-mono text-xs font-medium text-slate-900">
                                    {{ $device->asset_code ?? 'Not assigned' }}
                                    <details class="mt-2 font-sans text-sm" @if ($errors->assetCode->any()) open @endif>
                                        <summary class="cursor-pointer font-semibold text-indigo-700">Edit asset code</summary>
                                        <form method="POST" action="{{ route('admin.devices.asset-code.update', $device) }}" class="mt-2 space-y-2">
                                            @csrf
                                            @method('PATCH')
                                            <label for="edit_asset_code" class="sr-only">Asset Code</label>
                                            <input id="edit_asset_code" name="asset_code" type="text" maxlength="50"
                                                value="{{ old('asset_code', $device->asset_code) }}"
                                                class="block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                            @error('asset_code', 'assetCode')
                                                <p class="text-xs text-rose-700">{{ $message }}</p>
                                            @enderror
                                            <button type="submit" class="rounded-lg bg-indigo-600 px-3 py-2 text-xs font-semibold text-white">Save asset code</button>
                                        </form>
                                    </details>
                                </dd>
                            </div>

                            <div class="pt-3 sm:border-t sm:border-slate-100">
                                <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Enrollment Date</dt>
                                <dd class="mt-1 font-medium text-slate-900">
                                    {{ $device->enrolled_at ? $device->enrolled_at->copy()->timezone(config('app.timezone'))->format('M d, Y H:i') : 'Pending enrollment' }}
                                </dd>
                            </div>

                            <div class="pt-3 sm:border-t sm:border-slate-100">
                                <dt class="text-xs font-semibold uppercase tracking-wider text-slate-400">Last Seen</dt>
                                <dd class="mt-1 font-medium text-slate-900" x-text="live.last_seen_formatted || 'No pings received'">
                                    {{ $device->last_seen_at ? $device->last_seen_at->copy()->timezone(config('app.timezone'))->format('M d, Y H:i:s') : 'No pings received' }}
                                </dd>
                            </div>
                        </dl>
                    </div>
                </div>
                <a href="{{ route('admin.devices.browser', $device) }}" class="inline-flex rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-indigo-700">{{ $device->platform === 'android' ? 'Work Browser & Downloads' : 'Chrome Activity' }}</a>
            </div>

            <!-- Assigned Employee Card & Quick Reassign Trigger -->
            <div class="space-y-6">
                <div class="rounded-xl bg-white shadow-xs border border-slate-200 p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="text-sm font-semibold uppercase tracking-wider text-slate-500">Assigned Employee</h3>
                        <span class="rounded bg-indigo-50 px-2 py-0.5 text-xs text-indigo-700 font-medium">Current Owner</span>
                    </div>

                    @if ($device->employee)
                        <div class="flex items-center gap-3 pb-4 border-b border-slate-100">
                            <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-indigo-100 font-semibold text-sm text-indigo-700">
                                {{ strtoupper(substr($device->employee->name, 0, 1)) }}
                            </div>
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-bold text-slate-900 truncate">{{ $device->employee->name }}</p>
                                <p class="text-xs text-slate-500 truncate">{{ $device->employee->email }}</p>
                            </div>
                        </div>

                        <dl class="space-y-2.5 text-xs pt-3">
                            <div class="flex items-center justify-between">
                                <dt class="text-slate-400">Employee ID</dt>
                                <dd class="font-mono font-medium text-slate-800">{{ $device->employee->employee_id }}</dd>
                            </div>
                            <div class="flex items-center justify-between">
                                <dt class="text-slate-400">Department</dt>
                                <dd class="font-medium text-slate-800">{{ $device->employee->department }}</dd>
                            </div>
                            <div class="flex items-center justify-between">
                                <dt class="text-slate-400">Designation</dt>
                                <dd class="font-medium text-slate-800">{{ $device->employee->designation }}</dd>
                            </div>
                        </dl>

                        <div class="mt-4 pt-3 border-t border-slate-100 flex items-center justify-between gap-2">
                            <a
                                href="{{ route('admin.employees.show', $device->employee) }}"
                                class="text-xs font-semibold text-indigo-600 hover:text-indigo-800 transition"
                            >
                                View Profile &rarr;
                            </a>
                            @if (! $device->isRevoked())
                                <button
                                    type="button"
                                    @click="reassignModal = true"
                                    class="text-xs font-semibold text-slate-700 hover:text-slate-900 underline"
                                >
                                    Reassign
                                </button>
                            @endif
                        </div>
                    @else
                        <p class="text-xs text-slate-500 italic">No employee currently assigned.</p>
                    @endif
                </div>
            </div>
        </div>

        <!-- Section: Device Assignment History -->
        <div class="rounded-xl bg-white shadow-xs border border-slate-200 overflow-hidden">
            <div class="border-b border-slate-200 px-6 py-4 flex items-center justify-between">
                <div>
                    <h2 class="text-base font-semibold text-slate-900">Device Assignment History</h2>
                </div>
                <span class="rounded bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-600">
                    {{ $device->assignments->count() }} {{ Str::plural('event', $device->assignments->count()) }}
                </span>
            </div>

            @if ($device->assignments->isNotEmpty())
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                        <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wider text-slate-500">
                            <tr>
                                <th scope="col" class="px-6 py-3">Assigned Employee</th>
                                <th scope="col" class="px-6 py-3">Previous Employee</th>
                                <th scope="col" class="px-6 py-3">Assigned By</th>
                                <th scope="col" class="px-6 py-3">Assignment Date</th>
                                <th scope="col" class="px-6 py-3">Reassigned / Ended Date</th>
                                <th scope="col" class="px-6 py-3">Notes</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200 bg-white text-xs">
                            @foreach ($device->assignments as $assignment)
                                <tr class="hover:bg-slate-50/60 transition">
                                    <td class="whitespace-nowrap px-6 py-3.5 font-medium text-slate-900">
                                        <div class="flex items-center gap-2">
                                            @if ($assignment->isActive())
                                                <span class="h-2 w-2 rounded-full bg-emerald-500" title="Current Active Assignment"></span>
                                            @else
                                                <span class="h-2 w-2 rounded-full bg-slate-300"></span>
                                            @endif
                                            <span>{{ $assignment->employee?->name ?: 'Unknown' }}</span>
                                            <span class="font-mono text-slate-400 text-[10px]">({{ $assignment->employee?->employee_id }})</span>
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-3.5 text-slate-600">
                                        @if ($assignment->previousEmployee)
                                            <span>{{ $assignment->previousEmployee->name }}</span>
                                            <span class="font-mono text-slate-400 text-[10px]">({{ $assignment->previousEmployee->employee_id }})</span>
                                        @else
                                            <span class="text-slate-400 italic">Initial Provisioning</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-3.5 text-slate-600">
                                        {{ $assignment->assigner?->name ?: 'System' }}
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-3.5 text-slate-700">
                                        {{ $assignment->assigned_at->format('M d, Y H:i') }}
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-3.5">
                                        @if ($assignment->ended_at)
                                            <span class="text-slate-600">{{ $assignment->ended_at->format('M d, Y H:i') }}</span>
                                        @else
                                            <span class="inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-700 ring-1 ring-inset ring-emerald-600/20">
                                                Active Now
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-6 py-3.5 text-slate-500 max-w-xs truncate" title="{{ $assignment->notes }}">
                                        {{ $assignment->notes ?: '—' }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="p-6 text-center text-xs text-slate-400 italic">
                    No assignment records logged yet.
                </div>
            @endif
        </div>

        @if ($device->platform === 'android')
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-xs flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h3 class="text-sm font-semibold text-slate-900">Android Activity &amp; Location</h3>
                    <p class="text-xs text-slate-600 mt-0.5">Active time is reported as <strong>Screen-on time</strong> (Android has no true idle time).</p>
                </div>
                <div class="text-xs text-slate-700">
                    @if (isset($latestLocation) && $latestLocation)
                        <span class="font-medium">Last Location:</span>
                        <span class="font-mono">{{ number_format($latestLocation->latitude, 5) }}, {{ number_format($latestLocation->longitude, 5) }}</span>
                        <span class="text-slate-500">({{ $latestLocation->recorded_at?->diffForHumans() }})</span>
                    @else
                        <span class="text-slate-500">Location: Not reported (opt-in per policy)</span>
                    @endif
                </div>
            </div>
        @endif

        <!-- Section: Installed Applications Inventory -->
        <div class="rounded-xl bg-white shadow-xs border border-slate-200 overflow-hidden" x-data="{ query: '' }">
            <div class="border-b border-slate-200 px-6 py-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-base font-semibold text-slate-900">Installed Applications Inventory</h2>
                </div>
                <div class="flex items-center gap-3">
                    <span class="rounded bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700">
                        {{ $device->installedApplications->count() }} {{ Str::plural('application', $device->installedApplications->count()) }}
                    </span>
                    @if ($device->installedApplications->isNotEmpty())
                        <div class="relative">
                            <input
                                type="text"
                                x-model="query"
                                placeholder="Filter applications..."
                                class="rounded-lg border-0 bg-slate-50 py-1.5 pl-3 pr-3 text-xs text-slate-900 ring-1 ring-inset ring-slate-200 focus:bg-white focus:ring-2 focus:ring-indigo-600 w-44"
                            >
                        </div>
                    @endif
                </div>
            </div>

            @if ($device->installedApplications->isNotEmpty())
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                        <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wider text-slate-500">
                            <tr>
                                <th scope="col" class="px-6 py-3">Application Name</th>
                                <th scope="col" class="px-6 py-3">Version</th>
                                <th scope="col" class="px-6 py-3">Publisher / Vendor</th>
                                <th scope="col" class="px-6 py-3">Installation Date</th>
                                <th scope="col" class="px-6 py-3 text-right">Package Size</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200 bg-white text-xs">
                            @foreach ($device->installedApplications as $app)
                                <tr
                                    class="hover:bg-slate-50/60 transition"
                                    x-show="!query || '{{ strtolower(addslashes($app->name)) }}'.includes(query.toLowerCase()) || '{{ strtolower(addslashes($app->publisher)) }}'.includes(query.toLowerCase())"
                                >
                                    <td class="whitespace-nowrap px-6 py-3.5 font-semibold text-slate-900">
                                        <div class="flex items-center gap-2">
                                            <div class="flex h-6 w-6 items-center justify-center rounded bg-slate-100 text-slate-600 text-[10px] font-bold">
                                                {{ strtoupper(substr($app->name, 0, 1)) }}
                                            </div>
                                            <span>{{ $app->name }}</span>
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-3.5 font-mono text-slate-600">
                                        {{ $app->version ?: '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-3.5 text-slate-600">
                                        {{ $app->publisher ?: '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-3.5 text-slate-600">
                                        {{ $app->installed_at ? $app->installed_at->format('M d, Y') : '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-3.5 text-right font-mono text-slate-600">
                                        {{ $app->size ?: '—' }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <!-- Clean Empty State for Applications -->
                <div class="flex flex-col items-center justify-center py-12 px-4 text-center">
                    <div class="flex h-12 w-12 items-center justify-center rounded-2xl bg-slate-100 text-slate-400 mb-3 ring-1 ring-slate-200">
                        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                        </svg>
                    </div>
                    <h4 class="text-sm font-semibold text-slate-900">No applications synchronized yet</h4>
                    <p class="mt-1 max-w-sm text-xs text-slate-500">
                        Installed applications inventory will be retrieved and listed here once the Windows or Android device agent performs software inventory synchronization.
                    </p>
                </div>
            @endif
        </div>

        <!-- Restart Confirmation Modal (Alpine.js) -->
        <div
            x-show="restartModal"
            x-cloak
            class="fixed inset-0 z-50 overflow-y-auto"
            aria-labelledby="restart-modal-title"
            role="dialog"
            aria-modal="true"
        >
            <div class="flex min-h-screen items-end justify-center px-4 pt-4 pb-20 text-center sm:block sm:p-0">
                <div
                    x-show="restartModal"
                    x-transition:enter="ease-out duration-300"
                    x-transition:enter-start="opacity-0"
                    x-transition:enter-end="opacity-100"
                    x-transition:leave="ease-in duration-200"
                    x-transition:leave-start="opacity-100"
                    x-transition:leave-end="opacity-0"
                    class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs transition-opacity"
                    @click="restartModal = false"
                ></div>

                <span class="hidden sm:inline-block sm:h-screen sm:align-middle" aria-hidden="true">&#8203;</span>

                <div
                    x-show="restartModal"
                    x-transition:enter="ease-out duration-300"
                    x-transition:enter-start="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                    x-transition:enter-end="opacity-100 translate-y-0 sm:scale-100"
                    x-transition:leave="ease-in duration-200"
                    x-transition:leave-start="opacity-100 translate-y-0 sm:scale-100"
                    x-transition:leave-end="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                    class="relative z-10 inline-block transform overflow-hidden rounded-2xl bg-white text-left align-bottom shadow-xl transition-all sm:my-8 sm:w-full sm:max-w-md sm:align-middle"
                >
                    <div class="border-b border-slate-100 px-6 py-4 flex items-center justify-between">
                        <h3 class="text-base font-bold text-slate-900" id="restart-modal-title">Confirm Device Restart</h3>
                        <button type="button" @click="restartModal = false" class="text-slate-400 hover:text-slate-600">
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>

                    <form action="{{ route('admin.devices.commands.store', $device) }}" method="POST" class="p-6 space-y-4">
                        @csrf
                        <input type="hidden" name="type" value="restart">

                        <div class="rounded-lg bg-amber-50 border border-amber-200 p-4 text-sm text-amber-900">
                            @if ($device->platform === 'android')
                                The device will restart after receiving the command. Unsaved work may be lost.
                            @else
                                Device will restart in 30 seconds. Unsaved work may be lost.
                            @endif
                        </div>

                        <div class="flex items-center justify-end gap-3 pt-2">
                            <button
                                type="button"
                                @click="restartModal = false"
                                class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 transition"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                class="rounded-lg bg-rose-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-rose-500 transition"
                            >
                                Confirm Restart
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            @if (config('monitoring.wipe.enabled', false))
                <!-- Wipe Device Confirmation Modal (Super Admin Only) -->
                <div
                    x-show="wipeModal"
                    x-cloak
                    class="fixed inset-0 z-50 flex items-center justify-center p-4"
                    style="display: none;"
                >
                    <div class="fixed inset-0 bg-slate-900/60" @click="wipeModal = false"></div>
                    <div class="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-xl border border-rose-200">
                        <h3 class="text-lg font-semibold text-rose-900 mb-2">Confirm Remote Device Wipe</h3>
                        <p class="text-sm text-slate-600 mb-4">This will factory-reset <span class="font-semibold">{{ $device->name }}</span>. Type the exact device name and re-enter your password to confirm.</p>
                        <form method="POST" action="{{ route('admin.devices.commands.store', $device) }}" class="space-y-4">
                            @csrf
                            <input type="hidden" name="type" value="wipe">
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Device Name</label>
                                <input type="text" name="confirm_device_name" required placeholder="{{ $device->name }}" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Your Password</label>
                                <input type="password" name="password" required autocomplete="current-password" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            </div>
                            <div class="flex items-center justify-end gap-3 pt-2">
                                <button type="button" @click="wipeModal = false" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700">Cancel</button>
                                <button type="submit" class="rounded-lg bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-500">Confirm Wipe</button>
                            </div>
                        </form>
                    </div>
                </div>
            @endif
        </div>

        <!-- Reassignment Modal (Alpine.js) -->
        <div
            x-show="reassignModal"
            x-cloak
            @keydown.escape.window="reassignModal = false"
            class="fixed inset-0 z-50 overflow-y-auto"
            aria-labelledby="modal-title"
            role="dialog"
            aria-modal="true"
        >
            <div class="flex min-h-screen items-end justify-center px-4 pt-4 pb-20 text-center sm:block sm:p-0">
                <div
                    x-show="reassignModal"
                    x-transition:enter="ease-out duration-300"
                    x-transition:enter-start="opacity-0"
                    x-transition:enter-end="opacity-100"
                    x-transition:leave="ease-in duration-200"
                    x-transition:leave-start="opacity-100"
                    x-transition:leave-end="opacity-0"
                    class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs transition-opacity"
                    @click="reassignModal = false"
                ></div>

                <span class="hidden sm:inline-block sm:h-screen sm:align-middle" aria-hidden="true">&#8203;</span>

                <div
                    x-show="reassignModal"
                    x-transition:enter="ease-out duration-300"
                    x-transition:enter-start="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                    x-transition:enter-end="opacity-100 translate-y-0 sm:scale-100"
                    x-transition:leave="ease-in duration-200"
                    x-transition:leave-start="opacity-100 translate-y-0 sm:scale-100"
                    x-transition:leave-end="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                    class="relative z-10 inline-block transform overflow-hidden rounded-2xl bg-white text-left align-bottom shadow-xl transition-all sm:my-8 sm:w-full sm:max-w-lg sm:align-middle"
                >
                    <div class="border-b border-slate-100 px-6 py-4 flex items-center justify-between">
                        <h3 class="text-base font-bold text-slate-900" id="modal-title">Reassign Device</h3>
                        <button type="button" @click="reassignModal = false" class="text-slate-400 hover:text-slate-600">
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>

                    <form action="{{ route('admin.devices.reassign', $device) }}" method="POST" class="p-6 space-y-4">
                        @csrf

                        <div class="rounded-lg bg-slate-50 p-3 border border-slate-200 text-xs space-y-1">
                            <p class="text-slate-600">Device: <span class="font-semibold text-slate-900">{{ $device->name }}</span> ({{ $device->device_uid }})</p>
                            <p class="text-slate-600">Current Owner: <span class="font-semibold text-slate-900">{{ $device->employee?->name ?: 'Unassigned' }}</span></p>
                        </div>

                        <div>
                            <label for="modal_employee_id" class="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1">
                                Select New Employee <span class="text-rose-500">*</span>
                            </label>
                            <select
                                id="modal_employee_id"
                                name="employee_id"
                                required
                                class="block w-full rounded-lg border-0 bg-white px-3.5 py-2 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                            >
                                <option value="">Choose an active employee...</option>
                                @foreach ($activeEmployees as $emp)
                                    <option value="{{ $emp->id }}">
                                        {{ $emp->name }} ({{ $emp->employee_id }} • {{ $emp->department }})
                                    </option>
                                @endforeach
                            </select>
                            @error('employee_id')
                                <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                            @enderror
                            @if ($activeEmployees->isEmpty())
                                <p class="mt-1 text-xs text-amber-600">No other active employees are available for reassignment.</p>
                            @endif
                        </div>

                        <div>
                            <label for="reassign_notes" class="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1">
                                Reassignment Notes / Reason
                            </label>
                            <textarea
                                id="reassign_notes"
                                name="notes"
                                rows="3"
                                placeholder="e.g. Workstation reassigned due to department transfer..."
                                class="block w-full rounded-lg border-0 bg-white px-3.5 py-2 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 placeholder:text-slate-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                            ></textarea>
                            @error('notes')
                                <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="mt-5 flex items-center justify-end gap-3 pt-3 border-t border-slate-100">
                            <button
                                type="button"
                                @click="reassignModal = false"
                                class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 transition"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 transition"
                            >
                                Confirm Reassignment
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            @if (config('monitoring.wipe.enabled', false))
                <!-- Wipe Device Confirmation Modal (Super Admin Only) -->
                <div
                    x-show="wipeModal"
                    x-cloak
                    class="fixed inset-0 z-50 flex items-center justify-center p-4"
                    style="display: none;"
                >
                    <div class="fixed inset-0 bg-slate-900/60" @click="wipeModal = false"></div>
                    <div class="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-xl border border-rose-200">
                        <h3 class="text-lg font-semibold text-rose-900 mb-2">Confirm Remote Device Wipe</h3>
                        <p class="text-sm text-slate-600 mb-4">This will factory-reset <span class="font-semibold">{{ $device->name }}</span>. Type the exact device name and re-enter your password to confirm.</p>
                        <form method="POST" action="{{ route('admin.devices.commands.store', $device) }}" class="space-y-4">
                            @csrf
                            <input type="hidden" name="type" value="wipe">
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Device Name</label>
                                <input type="text" name="confirm_device_name" required placeholder="{{ $device->name }}" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Your Password</label>
                                <input type="password" name="password" required autocomplete="current-password" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            </div>
                            <div class="flex items-center justify-end gap-3 pt-2">
                                <button type="button" @click="wipeModal = false" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700">Cancel</button>
                                <button type="submit" class="rounded-lg bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-500">Confirm Wipe</button>
                            </div>
                        </form>
                    </div>
                </div>
            @endif
        </div>

        <!-- Offline Unlock Code Modal (Alpine.js) -->
        <div
            x-show="offlineUnlockModal"
            x-cloak
            class="fixed inset-0 z-50 overflow-y-auto"
            aria-labelledby="offline-unlock-modal-title"
            role="dialog"
            aria-modal="true"
        >
            <div class="flex min-h-screen items-end justify-center px-4 pt-4 pb-20 text-center sm:block sm:p-0">
                <div
                    x-show="offlineUnlockModal"
                    x-transition:enter="ease-out duration-300"
                    x-transition:enter-start="opacity-0"
                    x-transition:enter-end="opacity-100"
                    x-transition:leave="ease-in duration-200"
                    x-transition:leave-start="opacity-100"
                    x-transition:leave-end="opacity-0"
                    class="fixed inset-0 z-0 bg-slate-900/60 backdrop-blur-xs transition-opacity"
                    @click="offlineUnlockModal = false"
                ></div>

                <span class="hidden sm:inline-block sm:h-screen sm:align-middle" aria-hidden="true">&#8203;</span>

                <div
                    x-show="offlineUnlockModal"
                    x-transition:enter="ease-out duration-300"
                    x-transition:enter-start="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                    x-transition:enter-end="opacity-100 translate-y-0 sm:scale-100"
                    x-transition:leave="ease-in duration-200"
                    x-transition:leave-start="opacity-100 translate-y-0 sm:scale-100"
                    x-transition:leave-end="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                    class="relative z-10 inline-block transform overflow-hidden rounded-2xl bg-white text-left align-bottom shadow-xl transition-all sm:my-8 sm:w-full sm:max-w-md sm:align-middle"
                >
                    <div class="border-b border-slate-100 px-6 py-4 flex items-center justify-between">
                        <h3 class="text-base font-bold text-slate-900" id="offline-unlock-modal-title">Generate Offline Unlock Code</h3>
                        <button type="button" @click="offlineUnlockModal = false" class="text-slate-400 hover:text-slate-600">
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>

                    <form @submit.prevent="generateOfflineUnlockCode()" class="p-6 space-y-4">
                        <p class="text-xs text-slate-600">
                            Enter the challenge code displayed on the locked device screen. Provide the resulting 8-digit code to the user over phone or support channel.
                        </p>

                        <div>
                            <label for="offline_unlock_challenge" class="block text-sm font-medium text-slate-700">Device Challenge</label>
                            <input
                                id="offline_unlock_challenge"
                                type="text"
                                x-model="unlockChallenge"
                                required
                                minlength="4"
                                maxlength="64"
                                placeholder="e.g. 482910"
                                class="mt-1.5 block w-full rounded-lg border-0 bg-white px-3.5 py-2 font-mono text-sm tracking-widest text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 focus:ring-2 focus:ring-inset focus:ring-indigo-600"
                            >
                        </div>

                        <template x-if="unlockCodeError">
                            <div class="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs text-rose-700" x-text="unlockCodeError"></div>
                        </template>

                        <template x-if="unlockCodeResult">
                            <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-center">
                                <p class="text-xs font-medium text-emerald-700 uppercase tracking-wider">8-Digit Unlock Code</p>
                                <p class="mt-1 font-mono text-2xl font-bold tracking-[0.25em] text-emerald-900" x-text="unlockCodeResult"></p>
                            </div>
                        </template>

                        <div class="flex items-center justify-end gap-3 pt-2">
                            <button
                                type="button"
                                @click="offlineUnlockModal = false"
                                class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 transition"
                            >
                                Close
                            </button>
                            <button
                                type="submit"
                                :disabled="unlockCodeLoading"
                                class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 disabled:opacity-50 transition"
                            >
                                <span x-text="unlockCodeLoading ? 'Generating...' : 'Generate Code'"></span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            @if (config('monitoring.wipe.enabled', false))
                <!-- Wipe Device Confirmation Modal (Super Admin Only) -->
                <div
                    x-show="wipeModal"
                    x-cloak
                    class="fixed inset-0 z-50 flex items-center justify-center p-4"
                    style="display: none;"
                >
                    <div class="fixed inset-0 bg-slate-900/60" @click="wipeModal = false"></div>
                    <div class="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-xl border border-rose-200">
                        <h3 class="text-lg font-semibold text-rose-900 mb-2">Confirm Remote Device Wipe</h3>
                        <p class="text-sm text-slate-600 mb-4">This will factory-reset <span class="font-semibold">{{ $device->name }}</span>. Type the exact device name and re-enter your password to confirm.</p>
                        <form method="POST" action="{{ route('admin.devices.commands.store', $device) }}" class="space-y-4">
                            @csrf
                            <input type="hidden" name="type" value="wipe">
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Device Name</label>
                                <input type="text" name="confirm_device_name" required placeholder="{{ $device->name }}" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Your Password</label>
                                <input type="password" name="password" required autocomplete="current-password" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            </div>
                            <div class="flex items-center justify-end gap-3 pt-2">
                                <button type="button" @click="wipeModal = false" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700">Cancel</button>
                                <button type="submit" class="rounded-lg bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-500">Confirm Wipe</button>
                            </div>
                        </form>
                    </div>
                </div>
            @endif
        </div>
    </div>

    <script>
        function deviceLiveMonitor(initialData, liveUrl) {
            return {
                reassignModal: {{ $errors->hasAny(['employee_id', 'notes']) ? 'true' : 'false' }},
                restartModal: false,
                wipeModal: false,
                offlineUnlockModal: false,
                unlockChallenge: '',
                unlockCodeResult: null,
                unlockCodeError: null,
                unlockCodeLoading: false,
                live: initialData,
                timer: null,
                remoteTimer: null,
                remoteLoading: false,
                remoteError: null,
                remoteCopied: false,
                visibilityHandler: null,
                async startRemoteSession() {
                    this.remoteError = null;
                    this.remoteLoading = true;
                    try {
                        const res = await fetch('{{ route('admin.devices.remote-session.store', $device) }}', {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            credentials: 'same-origin',
                        });
                        const data = await res.json().catch(() => ({}));
                        if (!res.ok) {
                            this.remoteError = data.message || 'Unable to start remote session.';
                        } else if (data.session) {
                            this.live.remote_session = data.session;
                            this.startRemotePolling();
                        }
                    } catch (e) {
                        this.remoteError = 'Network error starting remote session.';
                    } finally {
                        this.remoteLoading = false;
                    }
                },
                async pollRemoteSession() {
                    const sess = this.live.remote_session;
                    if (!sess || !sess.status_url || !['requested', 'awaiting_approval', 'active'].includes(sess.status)) {
                        this.stopRemotePolling();
                        return;
                    }
                    try {
                        const res = await fetch(sess.status_url, {
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            credentials: 'same-origin',
                        });
                        if (res.ok) {
                            this.live.remote_session = await res.json();
                            if (!['requested', 'awaiting_approval', 'active'].includes(this.live.remote_session.status)) {
                                this.stopRemotePolling();
                            }
                        }
                    } catch (e) {}
                },
                async endRemoteSession() {
                    const sess = this.live.remote_session;
                    if (!sess || !sess.end_url) return;
                    try {
                        const res = await fetch(sess.end_url, {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            credentials: 'same-origin',
                        });
                        const data = await res.json().catch(() => ({}));
                        if (res.ok && data.session) {
                            this.live.remote_session = data.session;
                            this.stopRemotePolling();
                        }
                    } catch (e) {}
                },
                connectRustDesk() {
                    const sess = this.live.remote_session;
                    if (!sess || !sess.rustdesk_id) return;
                    const text = sess.rustdesk_password
                        ? `RustDesk ID: ${sess.rustdesk_id}\nPassword: ${sess.rustdesk_password}`
                        : sess.rustdesk_id;
                    if (navigator.clipboard) {
                        navigator.clipboard.writeText(text).then(() => {
                            this.remoteCopied = true;
                            setTimeout(() => { this.remoteCopied = false; }, 2500);
                        }).catch(() => {});
                    }
                    window.location.href = `rustdesk://${encodeURIComponent(sess.rustdesk_id)}`;
                },
                startRemotePolling() {
                    if (this.remoteTimer) clearInterval(this.remoteTimer);
                    this.remoteTimer = setInterval(() => this.pollRemoteSession(), 3000);
                },
                stopRemotePolling() {
                    if (this.remoteTimer) {
                        clearInterval(this.remoteTimer);
                        this.remoteTimer = null;
                    }
                },
                async generateOfflineUnlockCode() {
                    this.unlockCodeError = null;
                    this.unlockCodeResult = null;
                    this.unlockCodeLoading = true;
                    try {
                        const res = await fetch('{{ route('admin.devices.unlock-code', $device) }}', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            credentials: 'same-origin',
                            body: JSON.stringify({ challenge: this.unlockChallenge.trim() }),
                        });
                        const data = await res.json().catch(() => ({}));
                        if (!res.ok) {
                            this.unlockCodeError = data.message || 'Unable to generate offline unlock code.';
                        } else {
                            this.unlockCodeResult = data.code;
                        }
                    } catch (e) {
                        this.unlockCodeError = 'Network error while generating offline unlock code.';
                    } finally {
                        this.unlockCodeLoading = false;
                    }
                },
                async refresh() {
                    if (document.hidden) return;
                    try {
                        const res = await fetch(liveUrl, {
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            credentials: 'same-origin',
                        });
                        if (res.ok) {
                            this.live = await res.json();
                        }
                    } catch (e) {
                        // Keep existing snapshot on transient network error
                    }
                },
                startLoop() {
                    if (this.timer) clearInterval(this.timer);
                    this.timer = setInterval(() => this.refresh(), 5000);
                },
                stopLoop() {
                    if (this.timer) {
                        clearInterval(this.timer);
                        this.timer = null;
                    }
                },
                startPolling() {
                    if (!document.hidden) {
                        this.startLoop();
                        if (this.live.remote_session && ['requested', 'awaiting_approval', 'active'].includes(this.live.remote_session.status)) {
                            this.startRemotePolling();
                        }
                    }
                    this.visibilityHandler = () => {
                        if (document.hidden) {
                            this.stopLoop();
                        } else {
                            this.refresh();
                            this.startLoop();
                        }
                    };
                    document.addEventListener('visibilitychange', this.visibilityHandler);
                },
                destroy() {
                    this.stopLoop();
                    this.stopRemotePolling();
                    if (this.visibilityHandler) {
                        document.removeEventListener('visibilitychange', this.visibilityHandler);
                    }
                },
            };
        }
    </script>
</x-layouts.admin>
