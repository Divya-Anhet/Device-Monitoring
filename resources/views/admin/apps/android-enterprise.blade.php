<x-layouts.admin title="Enterprise Android Apps" headerTitle="Enterprise Android Apps">
    <div class="mx-auto max-w-6xl space-y-5">
        @if (session('status'))
            <p class="rounded-lg bg-green-50 p-3 text-green-800">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <ul class="rounded-lg bg-red-50 p-3 text-red-800">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif
        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="mb-3 text-lg font-semibold">Upload approved APK</h2>
            <form method="POST" action="{{ route('admin.android-apps.upload', $organization) }}" enctype="multipart/form-data" class="grid gap-3 sm:grid-cols-2">
                @csrf
                <label class="text-sm">Application name <input class="block w-full rounded border p-2" name="name" required maxlength="120"></label>
                <label class="text-sm">Package name <input class="block w-full rounded border p-2" name="package_id" required></label>
                <label class="text-sm">Version code <input class="block w-full rounded border p-2" name="version_code" type="number" min="1" required></label>
                <label class="text-sm">SHA-256 <input class="block w-full rounded border p-2 font-mono" name="sha256" minlength="64" maxlength="64" required></label>
                <label class="text-sm">APK file <input class="block" name="apk" type="file" accept=".apk" required></label>
                <button class="justify-self-start rounded-lg border border-indigo-300 px-4 py-2 text-indigo-800">Validate and upload</button>
            </form>
        </section>
        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="mb-3 text-lg font-semibold">Catalog and deployment</h2>
            @forelse ($apps as $app)
                <div class="border-t border-slate-100 py-3">
                    <p class="font-semibold">{{ $app->name }}</p>
                    <p class="mb-2 text-sm text-slate-600">{{ $app->package_id }} · {{ $app->version }} ({{ $app->version_code }})</p>
                    <div class="grid gap-3 lg:grid-cols-2">
                        @foreach (['device' => $devices, 'group' => $groups] as $targetType => $targets)
                            @if ($targets->isNotEmpty())
                                <form method="POST" action="{{ route('admin.android-apps.dispatch', [$organization, $app->id]) }}" class="flex flex-wrap items-end gap-2">
                                    @csrf
                                    <input type="hidden" name="target_type" value="{{ $targetType }}">
                                    <label class="text-sm">{{ ucfirst($targetType) }}
                                        <select class="block max-w-48 rounded border p-2" name="target_id" required>
                                            @foreach ($targets as $target)
                                                <option value="{{ $targetType === 'device' ? $target->device_id : $target->id }}">
                                                    {{ $targetType === 'device' ? $target->device?->name : $target->name }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <label class="text-sm">Action
                                        <select class="block rounded border p-2" name="action">
                                            @foreach (['install', 'uninstall', 'block', 'unblock'] as $action)
                                                <option value="{{ $action }}">{{ ucfirst($action) }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <button class="rounded-lg border border-indigo-300 px-3 py-2 text-sm text-indigo-800">Queue</button>
                                </form>
                            @endif
                        @endforeach
                    </div>
                </div>
            @empty
                <p class="text-sm text-slate-600">No approved applications yet.</p>
            @endforelse
            {{ $apps->links() }}
        </section>
        @include('admin.apps.android-signers')
        @if (config('android_management.policies_enabled'))
            @include('admin.apps.android-policy-editor')
            @include('admin.apps.android-experience')
            @include('admin.apps.android-policy-commands')
        @endif
        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="mb-3 text-lg font-semibold">Deployment history</h2>
            @forelse ($commands as $command)
                <div class="grid gap-1 border-b border-slate-100 py-2 text-sm">
                    <span>#{{ $command->id }} · {{ $command->payload['package_id'] }} · {{ ucfirst($command->payload['action']) }} · {{ ucfirst($command->status) }}</span>
                    @if ($command->result_message)
                        <span class="break-all text-slate-600">{{ $command->result_message }}</span>
                    @endif
                </div>
            @empty
                <p class="text-sm text-slate-600">No deployment commands yet.</p>
            @endforelse
            {{ $commands->links() }}
        </section>
    </div>
</x-layouts.admin>

