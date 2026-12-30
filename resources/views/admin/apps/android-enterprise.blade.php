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
        @include('admin.apps.android-apk-upload')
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
                    <span class="text-slate-600">Queued {{ \App\Support\DashboardTime::format($command->created_at) }}
                        @if ($command->completed_at) · Completed {{ \App\Support\DashboardTime::format($command->completed_at) }} @endif
                    </span>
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

