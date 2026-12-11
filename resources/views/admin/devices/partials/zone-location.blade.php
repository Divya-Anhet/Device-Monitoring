@php
    $zoneMap = config('zones', []);
    $selectClasses = 'block w-full rounded-lg border-0 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-xs ring-1 ring-inset ring-slate-300 focus:ring-2 focus:ring-inset focus:ring-indigo-600';
@endphp

<!-- Zone -->
<div>
    <label for="zone" class="block text-sm font-medium text-slate-700">
        Zone <span class="text-rose-500">*</span>
    </label>
    <div class="mt-1.5">
        <select id="zone" name="zone" required class="{{ $selectClasses }}">
            <option value="">Select a zone...</option>
            @foreach (array_keys($zoneMap) as $zoneName)
                <option value="{{ $zoneName }}" {{ old('zone') === $zoneName ? 'selected' : '' }}>{{ $zoneName }}</option>
            @endforeach
        </select>
    </div>
    @error('zone')
        <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
    @enderror
</div>

<!-- Location (depends on the selected zone) -->
<div>
    <label for="location" class="block text-sm font-medium text-slate-700">
        Location <span class="text-rose-500">*</span>
    </label>
    <div class="mt-1.5">
        <select id="location" name="location" required data-selected="{{ old('location') }}" class="{{ $selectClasses }}">
        </select>
    </div>
    @error('location')
        <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
    @enderror
</div>

<script>
    (function () {
        const locationsByZone = @json($zoneMap);
        const zone = document.getElementById('zone');
        const location = document.getElementById('location');

        function fillLocations(selected) {
            const items = locationsByZone[zone.value] || [];
            location.innerHTML = '';
            location.add(new Option(items.length ? 'Select a location...' : 'Select a zone first...', ''));
            items.forEach(function (item) {
                location.add(new Option(item, item, false, item === selected));
            });
        }

        zone.addEventListener('change', function () { fillLocations(''); });
        fillLocations(location.dataset.selected || '');
    })();
</script>
