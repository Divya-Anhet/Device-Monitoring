@php($apkMaxBytes = \App\Services\AndroidApkUploadLimits::maxFileBytes())
<section class="rounded-xl border border-slate-200 bg-white p-5" data-apk-review>
    <h2 class="mb-3 text-lg font-semibold">Upload approved APK</h2>
    <form method="POST" action="{{ route('admin.android-apps.upload', $organization) }}" enctype="multipart/form-data"
          data-analyze-url="{{ route('admin.android-apps.analyze', $organization) }}" data-apk-max-bytes="{{ $apkMaxBytes }}" class="space-y-3">
        @csrf
        <p id="android-apk-size-limit" class="text-sm text-slate-600">
            Maximum APK size is {{ \App\Services\AndroidApkUploadLimits::describeBytes($apkMaxBytes) }}.
        </p>
        @if ($apkMaxBytes > \App\Services\AndroidAppJobs::MAX_INSTALL_APK_BYTES)
            <p class="text-sm text-slate-600">Current Android Agents can remotely install APKs up to 100 MiB.</p>
        @endif
        <label class="block text-sm">APK file
            <input class="block" name="apk" type="file" accept=".apk" aria-describedby="android-apk-size-limit" @disabled($apkMaxBytes === 0) required>
        </label>
        <p data-apk-status role="status" class="text-sm"></p>
        <dl data-apk-metadata hidden class="grid gap-2 text-sm sm:grid-cols-2"></dl>
        <label data-apk-name hidden class="text-sm">Catalog display name (optional)
            <input name="name" class="block w-full max-w-md rounded border p-2" maxlength="120">
        </label>
        <div class="flex flex-wrap gap-3">
            <button type="button" data-apk-retry class="rounded border px-3 py-2 disabled:opacity-50" disabled>Analyze selected APK</button>
            <button type="button" data-apk-review-signer hidden class="rounded border px-3 py-2">Review signing certificate</button>
            <button data-apk-submit class="rounded border border-indigo-300 px-3 py-2 text-indigo-800 disabled:opacity-50" disabled>Validate and upload</button>
        </div>
        <noscript><p>Enable JavaScript to analyze and review APK files in this dashboard.</p></noscript>
    </form>
</section>
