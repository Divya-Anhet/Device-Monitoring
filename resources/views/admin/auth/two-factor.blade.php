<x-layouts.admin :title="'Two-Factor Challenge - ' . config('app.name')" headerTitle="Two-Factor Verification">
    <div class="max-w-md mx-auto mt-10 rounded-xl border border-slate-200 bg-white p-6 shadow-xs">
        <h2 class="text-lg font-semibold text-slate-900 mb-2">Enter Authenticator Code</h2>
        <p class="text-sm text-slate-600 mb-4">Enter the 6-digit TOTP code from your authenticator app.</p>
        <form method="POST" action="{{ route('admin.two-factor.verify') }}" class="space-y-4">
            @csrf
            <input type="text" name="code" required autofocus maxlength="6" pattern="\d{6}" placeholder="000000" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-center font-mono text-lg tracking-widest">
            <button type="submit" class="w-full rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">Verify</button>
        </form>
    </div>
</x-layouts.admin>
