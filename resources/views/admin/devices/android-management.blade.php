<x-layouts.admin title="Android management enrollment" headerTitle="Android management enrollment">
    <section class="mx-auto max-w-3xl space-y-5 rounded-xl border border-slate-200 bg-white p-6">
        <a href="{{ route('admin.devices.show', $device) }}" class="text-sm font-semibold text-indigo-700">Back to device</a>
        <h1 class="text-xl font-semibold">{{ $device->name }} &middot; {{ $device->device_uid }}</h1>

        @if (session('status'))
            <p role="status" class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <ul role="alert" class="list-inside list-disc rounded-lg bg-rose-50 p-3 text-sm text-rose-800">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        @unless ($management)
            <p class="text-sm text-slate-600">This device uses Standard Monitoring. Select your organization to authorize Fully Managed enrollment.</p>
            <form method="POST" action="{{ route('admin.devices.android-management.authorize', $device) }}" class="space-y-3">
                @csrf
                <label for="authorization_organization" class="block text-sm font-semibold">Management organization</label>
                <select id="authorization_organization" name="organization_id" required class="block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    <option value="">Select an organization</option>
                    @foreach ($organizations as $organization)
                        <option value="{{ $organization->id }}" @selected(old('organization_id') === $organization->id)>{{ $organization->name }}</option>
                    @endforeach
                </select>
                <button class="rounded-lg bg-indigo-700 px-4 py-2 text-sm font-semibold text-white">Authorize Android management</button>
            </form>
        @else
            <dl class="grid gap-3 rounded-lg bg-slate-50 p-4 text-sm sm:grid-cols-2">
                <div><dt class="font-semibold">Organization</dt><dd>{{ $organizationName }}</dd></div>
                <div><dt class="font-semibold">Management enrollment</dt><dd>{{ $management->isStandardMonitoring() ? 'Standard Monitoring' : ucfirst(str_replace('_', ' ', $management->state)) }}</dd></div>
                <div><dt class="font-semibold">Last management check-in</dt><dd>{{ \App\Support\DashboardTime::format($management->reported_at) ?? 'None' }}</dd></div>
                <div><dt class="font-semibold">Last reported Device Owner status</dt><dd>{{ isset($management->capabilities['device_owner']) ? ($management->capabilities['device_owner'] ? 'Yes' : 'No') : 'Not reported' }}</dd></div>
                @if (isset($management->capabilities['sdk_int']))
                    <div><dt class="font-semibold">Last reported Android API</dt><dd>{{ $management->capabilities['sdk_int'] }}</dd></div>
                @endif
                <div>
                    <dt class="font-semibold">USB data signaling restriction</dt>
                    <dd>
                        @if (! array_key_exists('usb_data_signaling', $management->capabilities ?? []))
                            Not reported
                        @elseif ($management->capabilities['usb_data_signaling'])
                            Supported
                        @else
                            <span class="font-medium text-amber-800">Unsupported by device hardware</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="font-semibold">Admin sensor permission grants</dt>
                    <dd>
                        @if (! array_key_exists('sensor_permission_grants', $management->capabilities ?? []))
                            Not reported
                        @elseif ($management->capabilities['sensor_permission_grants'])
                            Supported
                        @else
                            <span class="font-medium text-amber-800">Unsupported</span>
                        @endif
                    </dd>
                </div>
                @if ($management->ticket_expires_at?->isFuture())
                    <div><dt class="font-semibold">Outstanding ticket expires</dt><dd>{{ \App\Support\DashboardTime::format($management->ticket_expires_at) }}</dd></div>
                @endif
            </dl>

            @if ($management->isStandardMonitoring())
                <p class="text-sm text-slate-600">This device is still assigned to its organization. Use Reset Enrollment on the device details page for a new standard code.</p>
                @unless ($device->isRevoked())
                    <form method="POST" action="{{ route('admin.devices.android-management.authorize', $device) }}" class="space-y-3 border-t border-slate-200 pt-4">
                        @csrf
                        <input type="hidden" name="organization_id" value="{{ $management->organization_id }}">
                        <p class="text-sm text-slate-600">Existing policy assignments can apply again after Fully Managed provisioning and Device Owner check-in.</p>
                        <button class="rounded-lg border border-indigo-200 px-4 py-2 text-sm font-semibold text-indigo-700">Authorize Fully Managed Android again</button>
                    </form>
                @endunless
            @elseif ($management->state === 'revoked')
                <form method="POST" action="{{ route('admin.devices.android-management.reauthorize', $device) }}" class="space-y-3">
                    @csrf
                    <p class="text-sm text-slate-600">Recovery retains the device record and its enrolled identity. The device must redeem a fresh ticket before it can check in as managed again.</p>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="confirm" value="1" required> I confirm this device is approved for recovery.</label>
                    <button class="rounded-lg bg-indigo-700 px-4 py-2 text-sm font-semibold text-white">Reauthorize for recovery</button>
                </form>
            @elseif (! $device->isRevoked())
                @if ($readinessIssues !== [])
                    <div role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                        <p class="font-semibold">Enrollment ticket unavailable</p>
                        <ul class="mt-2 list-inside list-disc space-y-1">
                            @foreach ($readinessIssues as $issue)
                                <li>{{ $issue }}</li>
                            @endforeach
                        </ul>
                    </div>
                @else
                    <p class="text-sm text-slate-600">Scan the QR during supported Android Setup Wizard provisioning. An existing Device Owner can enter the ticket in Device Agent for recovery.</p>
                    <form method="POST" action="{{ route('admin.devices.android-management.issue', $device) }}">
                        @csrf
                        <button class="rounded-lg bg-indigo-700 px-4 py-2 text-sm font-semibold text-white">Issue 15-minute enrollment ticket</button>
                    </form>
                @endif

                @if ($token)
                    <div class="space-y-3 rounded-lg border border-amber-200 bg-amber-50 p-4">
                        <p class="text-sm">Use this single-use ticket only for the authorized device.</p>
                        <div class="inline-flex bg-white p-3">{!! \SimpleSoftwareIO\QrCode\Facades\QrCode::size(260)->generate($qr) !!}</div>
                        <p class="break-all font-mono text-sm">{{ $token }}</p>
                    </div>
                @endif

                @if (config('android_management.enterprise_apps_enabled') && config('android_management.policies_enabled'))
                    <a href="{{ route('admin.android-apps.index', $management->organization_id) }}" class="block text-sm font-semibold text-indigo-700">Enterprise Android apps and security</a>
                @endif

                <form method="POST" action="{{ route('admin.devices.android-management.revoke', $device) }}" class="space-y-3 border-t border-slate-200 pt-4">
                    @csrf
                    <p class="text-sm text-slate-600">Revocation stops management access and cancels outstanding tickets. Policies already applied on Android may remain in effect. Roll them back first if the device is available.</p>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="confirm" value="1" required> I confirm revocation of this device's management authorization.</label>
                    <button class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-2 text-sm font-semibold text-rose-800">Revoke management authorization</button>
                </form>
            @endif
            @unless ($management->isStandardMonitoring())
                <div class="space-y-3 border-t border-slate-200 pt-4">
                    <h2 class="text-sm font-semibold">Return to Standard Monitoring</h2>
                    @if ($standardMonitoringBlock)
                        <p class="text-sm text-slate-600">{{ $standardMonitoringBlock }}</p>
                    @else
                        <form method="POST" action="{{ route('admin.devices.android-management.return-to-standard', $device) }}" class="space-y-3">
                            @csrf
                            <p class="text-sm text-slate-600">Issue a standard enrollment code for this same device. Outstanding management tickets will be canceled.</p>
                            <label class="flex items-start gap-2 text-sm">
                                <input class="mt-1" type="checkbox" name="confirm_no_device_owner" value="1" required>
                                I checked that this tablet is not Device Owner and that nobody is provisioning it.
                            </label>
                            <button class="rounded-lg border border-indigo-200 px-4 py-2 text-sm font-semibold text-indigo-700">Return to Standard Monitoring</button>
                        </form>
                    @endif
                </div>
            @endunless
        @endunless
    </section>
</x-layouts.admin>
