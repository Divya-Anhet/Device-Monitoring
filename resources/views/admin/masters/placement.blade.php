@php
    $isLocation = $resource === 'locations';
    $entry = $isLocation ? 'location' : 'zone';
    $title = ucfirst($resource);
    $route = 'admin.masters.' . $resource;
@endphp

<x-layouts.admin :title="$title . ' - ' . config('app.name')" :header-title="$title">
    <div class="space-y-6">
        <h1 class="text-2xl font-bold text-slate-900">{{ $title }}</h1>

        <section class="space-y-4 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="font-semibold text-slate-900">{{ $editing ? 'Edit ' : 'Add ' }}{{ $entry }}</h2>

            @if ($errors->any())
                <ul role="alert" class="space-y-1 rounded-lg bg-rose-50 p-3 text-sm text-rose-700">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif

            @if ($isLocation && $zones->isEmpty())
                <p class="text-sm text-slate-600"><a class="font-semibold text-indigo-700" href="{{ route('admin.masters.zones') }}">Add a zone</a> before creating a location.</p>
            @else
                <form method="POST" action="{{ $editing ? route($route . '.update', $editing) : route($route . '.store') }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    @if ($editing)
                        @method('PATCH')
                    @endif

                    @if ($isLocation)
                        @if ($editing)
                            <p class="w-full text-sm text-slate-600">Zone <span class="font-semibold text-slate-900">{{ $editing->zone->name }}</span></p>
                        @else
                            <label class="min-w-44 text-sm font-medium text-slate-700">Zone
                                <select name="zone_id" required class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2">
                                    <option value="">Select a zone</option>
                                    @foreach ($zones as $zone)
                                        <option value="{{ $zone->id }}" @selected(old('zone_id') == $zone->id)>{{ $zone->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endif
                    @endif

                    <label class="w-full text-sm font-medium text-slate-700 sm:w-auto">{{ ucfirst($entry) }} name
                        <input type="text" name="name" value="{{ old('name', $editing?->name) }}" maxlength="120" required
                            class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2">
                    </label>
                    <button class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white">{{ $editing ? 'Save changes' : 'Add ' . $entry }}</button>
                    @if ($editing)
                        <a href="{{ route($route) }}" class="rounded-lg px-3 py-2 text-sm font-semibold text-slate-700">Cancel</a>
                    @endif
                </form>
            @endif
        </section>

        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-slate-600">
                        <tr>
                            <th scope="col" class="px-4 py-3">{{ ucfirst($entry) }}</th>
                            <th scope="col" class="px-4 py-3">{{ $isLocation ? 'Zone' : 'Locations' }}</th>
                            <th scope="col" class="px-4 py-3"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($records as $record)
                            <tr>
                                <td class="break-words px-4 py-3 font-medium text-slate-900">{{ $record->name }}</td>
                                <td class="px-4 py-3 text-slate-600">{{ $isLocation ? $record->zone->name : $record->locations_count }}</td>
                                <td class="px-4 py-3 text-right space-x-3">
                                    <a href="{{ route($route, ['edit' => $record->id]) }}" aria-label="Edit {{ $record->name }}" class="font-semibold text-indigo-700">Edit</a>
                                    <form method="POST" action="{{ route($route . '.destroy', $record) }}" class="inline">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" aria-label="Delete {{ $record->name }}" class="font-semibold text-rose-700">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="px-4 py-6 text-slate-500">No {{ $resource }} added yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($records->hasPages())
                <div class="border-t border-slate-200 p-4">{{ $records->links() }}</div>
            @endif
        </section>
    </div>
</x-layouts.admin>
