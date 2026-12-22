<x-layouts.admin :title="'Managed Apps - ' . config('app.name')" headerTitle="Managed App Catalog">
    <div class="max-w-6xl mx-auto space-y-6">
        <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-xs">
            <h2 class="text-base font-semibold text-slate-900 mb-4">Add Managed Application</h2>
            <form method="POST" action="{{ route('admin.apps.store') }}" class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @csrf
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">App Name</label>
                    <input type="text" name="name" value="{{ old('name') }}" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">Platform</label>
                    <select name="platform" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        <option value="windows" @selected(old('platform') === 'windows')>Windows</option>
                        <option value="android" @selected(old('platform') === 'android')>Android</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">Package ID / MSI / Winget ID</label>
                    <input type="text" name="package_id" value="{{ old('package_id') }}" required placeholder="e.g. com.example.app or Mozilla.Firefox" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">Version</label>
                    <input type="text" name="version" value="{{ old('version') }}" required placeholder="e.g. 1.0.0" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">HTTPS Download URL</label>
                    <input type="url" name="download_url" value="{{ old('download_url') }}" required placeholder="https://..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">SHA-256 (64 hex chars)</label>
                    <input type="text" name="sha256" value="{{ old('sha256') }}" required pattern="[a-fA-F0-9]{64}" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                </div>
                <div class="sm:col-span-2">
                    <label class="block text-xs font-medium text-slate-700 mb-1">Silent Arguments (Windows optional)</label>
                    <input type="text" name="silent_args" value="{{ old('silent_args') }}" placeholder="/qn /norestart or /S" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                </div>
                <div class="flex items-end">
                    <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">Add to Catalog</button>
                </div>
            </form>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white shadow-xs overflow-hidden">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">
                    <tr>
                        <th class="px-4 py-3">Name</th>
                        <th class="px-4 py-3">Platform</th>
                        <th class="px-4 py-3">Package ID</th>
                        <th class="px-4 py-3">Version</th>
                        <th class="px-4 py-3">SHA-256</th>
                        <th class="px-4 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($apps as $app)
                        <tr>
                            <td class="px-4 py-3 font-medium text-slate-900">{{ $app->name }}</td>
                            <td class="px-4 py-3 uppercase text-xs font-semibold text-slate-600">{{ $app->platform }}</td>
                            <td class="px-4 py-3 font-mono text-xs text-slate-700">{{ $app->package_id }}</td>
                            <td class="px-4 py-3 text-slate-700">{{ $app->version }}</td>
                            <td class="px-4 py-3 font-mono text-xs text-slate-500">{{ substr($app->sha256, 0, 16) }}...</td>
                            <td class="px-4 py-3 text-right">
                                <form method="POST" action="{{ route('admin.apps.destroy', $app) }}" onsubmit="return confirm('Remove {{ $app->name }} from catalog?');" class="inline">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="text-xs font-semibold text-rose-600 hover:text-rose-800">Remove</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-8 text-center text-slate-500">No managed apps in catalog yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-layouts.admin>
