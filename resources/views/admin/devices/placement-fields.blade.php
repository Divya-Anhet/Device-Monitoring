@php
    $selectedZone = (string) old('zone_id');
    $selectedLocation = (string) old('location_id');
@endphp

<div class="grid gap-4 sm:grid-cols-2 sm:col-span-2" x-data="{ zoneId: @js($selectedZone) }">
    <label for="zone_id" class="block text-sm font-medium text-slate-700">
        Zone <span class="text-rose-500">*</span>
        <select id="zone_id" name="zone_id" required x-model="zoneId" @change="$refs.location.value = ''"
            class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm">
            <option value="">Select a zone</option>
            @foreach ($zones as $zone)
                <option value="{{ $zone->id }}" @selected($selectedZone === (string) $zone->id)>{{ $zone->name }}</option>
            @endforeach
        </select>
    </label>
    <label for="location_id" class="block text-sm font-medium text-slate-700">
        Location <span class="text-rose-500">*</span>
        <select id="location_id" name="location_id" required x-ref="location"
            class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm">
            <option value="" x-text="zoneId ? 'Select a location' : 'Select a zone first'">Select a location</option>
            @foreach ($zones as $zone)
                @foreach ($zone->locations as $location)
                    <option value="{{ $location->id }}" :hidden="zoneId !== '{{ $zone->id }}'" :disabled="zoneId !== '{{ $zone->id }}'"
                        @selected($selectedZone === (string) $zone->id && $selectedLocation === (string) $location->id)>{{ $location->name }}</option>
                @endforeach
            @endforeach
        </select>
    </label>

    @if (! $zones->contains(fn ($zone) => $zone->locations->isNotEmpty()))
        <p class="text-sm text-slate-600 sm:col-span-2">Add a zone and its locations in <a class="font-semibold text-indigo-700" href="{{ route('admin.masters.zones') }}">Master → Zones</a>.</p>
    @endif
</div>
