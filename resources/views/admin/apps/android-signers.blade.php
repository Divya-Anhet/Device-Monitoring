@php
    $configuredSigners = \App\Services\AndroidSignerTrust::configured($organization);
    $signerDecisions = \App\Services\AndroidSignerTrust::decisions($organization);
    $signers = collect($configuredSigners)->merge($signerDecisions->keys())->unique()->sort();
    $recentDecisions = \App\Models\AuditLog::with('user')
        ->whereIn('action', ['android_app.signer_approved', 'android_app.signer_revoked'])
        ->where('meta->organization_id', $organization)->latest('id')->limit(15)->get();
@endphp
<section id="apk-signing-certificates" class="rounded-xl border border-slate-200 bg-white p-5">
    <h2 class="text-lg font-semibold">APK signing certificates</h2>
    <p class="my-2 text-sm text-slate-600">Confirm the certificate SHA-256 with the application owner before approval. Dashboard revocation takes precedence over server configuration.</p>
    <ul class="mb-4 divide-y text-sm">
        @forelse ($signers as $signer)
            <li class="py-2"><code class="break-all">{{ $signer }}</code>
                <span class="ml-2">{{ $signerDecisions->has($signer) ? ($signerDecisions[$signer] ? 'Approved' : 'Revoked') : 'Approved in server configuration' }}</span>
            </li>
        @empty
            <li class="py-2">No certificate approvals recorded.</li>
        @endforelse
    </ul>
    <form method="POST" action="{{ route('admin.android-apps.signers.decide', $organization) }}" class="grid gap-3" data-apk-signer-form>
        @csrf
        <label class="text-sm">Certificate SHA-256 <input name="fingerprint" class="block w-full rounded border p-2" pattern="[A-Fa-f0-9]{64}" maxlength="64" required></label>
        <label class="text-sm">Reason <input name="reason" class="block w-full rounded border p-2" maxlength="200" required></label>
        <label class="text-sm"><input name="confirm" type="checkbox" value="1" required> Confirm the certificate and organization <code>{{ $organization }}</code></label>
        <label class="text-sm"><input name="identity_verified" type="checkbox" value="1"> For approval, I independently verified this fingerprint with the application owner or a trusted source.</label>
        <p data-signer-feedback role="status" class="text-sm"></p>
        <div class="flex gap-3">
            <button name="approved" value="1" class="rounded border px-3 py-2">Approve certificate</button>
            <button name="approved" value="0" class="rounded border border-red-300 px-3 py-2 text-red-800">Revoke certificate</button>
        </div>
    </form>
    @if ($recentDecisions->isNotEmpty())
        <details class="mt-5 text-sm">
            <summary>Recent approval history</summary>
            @foreach ($recentDecisions as $decision)
                <p class="border-t py-2">{{ \App\Support\DashboardTime::format($decision->created_at) }} · {{ $decision->user?->name }} ·
                    {{ $decision->action === 'android_app.signer_approved' ? 'Approved' : 'Revoked' }}
                    · <code class="break-all">{{ $decision->meta['fingerprint'] }}</code>
                    · {{ $decision->meta['reason'] }}</p>
            @endforeach
        </details>
    @endif
</section>
