<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Location;
use App\Models\Zone;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PlacementMasterController extends Controller
{
    public function zones(Request $request): View
    {
        return view('admin.masters.placement', [
            'resource' => 'zones',
            'records' => Zone::withCount('locations')->orderBy('name')->orderBy('id')->paginate(20),
            'editing' => $request->query('edit') ? Zone::findOrFail($request->integer('edit')) : null,
        ]);
    }

    public function locations(Request $request): View
    {
        return view('admin.masters.placement', [
            'resource' => 'locations',
            'records' => Location::with('zone')->orderBy('name')->orderBy('id')->paginate(20),
            'editing' => $request->query('edit') ? Location::with('zone')->findOrFail($request->integer('edit')) : null,
            'zones' => Zone::orderBy('name')->get(),
        ]);
    }

    public function storeZone(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120', Rule::unique('zones')]]);

        DB::transaction(function () use ($data) {
            $zone = Zone::create($data);
            AuditLogger::log('zone_created', $zone, $data);
        });

        return redirect()->route('admin.masters.zones')->with('status', 'Zone added.');
    }

    public function updateZone(Request $request, Zone $zone): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120', Rule::unique('zones')->ignore($zone)]]);

        DB::transaction(function () use ($zone, $data) {
            $zone->update($data);
            AuditLogger::log('zone_updated', $zone, $data);
        });

        return redirect()->route('admin.masters.zones')->with('status', 'Zone updated.');
    }

    public function storeLocation(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'zone_id' => ['required', 'integer', 'exists:zones,id'],
            'name' => ['required', 'string', 'max:120', Rule::unique('locations')->where('zone_id', $request->integer('zone_id'))],
        ]);

        DB::transaction(function () use ($data) {
            $location = Location::create($data);
            AuditLogger::log('location_created', $location, $data);
        });

        return redirect()->route('admin.masters.locations')->with('status', 'Location added.');
    }

    public function updateLocation(Request $request, Location $location): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('locations')->where('zone_id', $location->zone_id)->ignore($location)],
        ]);

        DB::transaction(function () use ($location, $data) {
            $location->update($data);
            AuditLogger::log('location_updated', $location, ['zone_id' => $location->zone_id] + $data);
        });

        return redirect()->route('admin.masters.locations')->with('status', 'Location updated.');
    }

    public function destroyZone(Zone $zone): RedirectResponse
    {
        if ($zone->locations()->exists() || Device::where('zone_id', $zone->id)->exists()) {
            return redirect()->route('admin.masters.zones')
                ->withErrors(['zone' => 'Cannot delete a zone that has locations or assigned devices.']);
        }

        DB::transaction(function () use ($zone) {
            AuditLogger::log('zone_deleted', $zone, ['name' => $zone->name]);
            $zone->delete();
        });

        return redirect()->route('admin.masters.zones')->with('status', 'Zone deleted.');
    }

    public function destroyLocation(Location $location): RedirectResponse
    {
        if (Device::where('location_id', $location->id)->exists()) {
            return redirect()->route('admin.masters.locations')
                ->withErrors(['location' => 'Cannot delete a location that has assigned devices.']);
        }

        DB::transaction(function () use ($location) {
            AuditLogger::log('location_deleted', $location, ['zone_id' => $location->zone_id, 'name' => $location->name]);
            $location->delete();
        });

        return redirect()->route('admin.masters.locations')->with('status', 'Location deleted.');
    }
}
