<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\RemoteSupportSession;
use App\Services\RemoteSupport;
use App\Services\RustDeskAudit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RemoteSupportController extends Controller
{
    public function index(Device $device): View
    {
        abort_unless(RemoteSupport::enabled(), 404);

        return view('admin.devices.remote-support', [
            'device' => $device,
            'reason' => RemoteSupport::unavailableReason($device),
            'openSession' => RemoteSupport::open($device)->first(),
            'auditAvailable' => RustDeskAudit::available(),
            'history' => RemoteSupportSession::where('device_id', $device->id)->with('requester')->latest('id')->limit(20)->get(),
        ]);
    }

    public function register(Request $request, Device $device): RedirectResponse
    {
        abort_unless(RemoteSupport::enabled(), 404);
        $validated = $request->validate([
            'rustdesk_peer_id' => ['nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]{2,31}$/D',
                Rule::unique('devices', 'rustdesk_peer_id')->ignore($device->id)],
        ]);

        DB::transaction(function () use ($device, $validated) {
            $current = Device::lockForUpdate()->findOrFail($device->id);
            abort_unless($current->isEnrolled(), 422, 'Enroll the device before registering RustDesk.');
            abort_if(RemoteSupport::open($current)->exists(), 409, 'Close the current support request before changing the RustDesk ID.');
            $current->rustdesk_peer_id = $validated['rustdesk_peer_id'] ?? null;
            if ($current->isDirty()) {
                $current->save();
                \App\Services\AuditLogger::log('remote_support.peer_updated', $current);
            }
        });

        return back()->with('status', 'RustDesk ID updated.');
    }

    public function store(Device $device): RedirectResponse
    {
        abort_unless(RemoteSupport::enabled(), 404);

        $session = DB::transaction(function () use ($device) {
            $current = Device::lockForUpdate()->findOrFail($device->id);
            $reason = RemoteSupport::unavailableReason($current);
            abort_if($reason !== null, 422, $reason ?? '');
            abort_if(RemoteSupport::open($current)->exists(), 409, 'A remote support request is already open.');

            $created = RemoteSupportSession::create([
                'device_id' => $current->id,
                'requested_by' => auth()->id(),
                'scope' => RemoteSupport::scope($current),
                'peer_id' => $current->rustdesk_peer_id,
                'status' => 'requested',
                'expires_at' => now()->addMinutes(3),
            ]);
            RemoteSupport::audit('requested', $created);

            return $created;
        });

        return redirect()->route('admin.devices.remote-support', $device)
            ->with('status', "Support request #{$session->id} sent. Wait for the employee to reply.");
    }

    public function launch(Device $device, RemoteSupportSession $session): View
    {
        abort_unless(RemoteSupport::enabled(), 404);

        $authorized = DB::transaction(function () use ($device, $session) {
            $current = Device::lockForUpdate()->findOrFail($device->id);
            abort_if(RemoteSupport::unavailableReason($current) !== null, 422, 'The device is no longer ready.');
            $open = RemoteSupport::open($current)->whereKey($session->id)->lockForUpdate()->firstOrFail();
            abort_unless($open->requested_by === auth()->id(), 403);
            abort_unless(in_array($open->status, ['approved', 'handed_off'], true), 409, 'Employee approval is required.');
            if ($open->status === 'approved') {
                $open->update(['status' => 'handed_off', 'handed_off_at' => now(), 'expires_at' => now()->addHours(2)]);
                RemoteSupport::audit('handed_off', $open);
            }

            return $open;
        });

        return view('admin.devices.remote-support-launch', ['device' => $device, 'session' => $authorized]);
    }

    public function verify(Request $request, Device $device, RemoteSupportSession $session, RustDeskAudit $audit): RedirectResponse
    {
        abort_unless(RemoteSupport::enabled() && RustDeskAudit::available() && $session->device_id === $device->id, 404);
        abort_unless($session->requested_by === auth()->id(), 403);
        abort_unless($session->handed_off_at, 409, 'Open the RustDesk handoff first.');

        $data = $request->validate(['controller_peer_id' => ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]{2,31}$/D']]);
        abort_if($session->controller_peer_id && $session->controller_peer_id !== $data['controller_peer_id'], 409);
        $connection = $audit->connection($session, $data['controller_peer_id']);
        if (! $connection) {
            return back()->with('status', 'RustDesk has no matching connection record yet.');
        }

        DB::transaction(function () use ($session, $connection) {
            Device::lockForUpdate()->findOrFail($session->device_id);
            $record = RemoteSupportSession::lockForUpdate()->findOrFail($session->id);
            $key = $connection['provider_connection_key'];
            abort_if($record->provider_connection_key && $record->provider_connection_key !== $key, 409);
            abort_if(RemoteSupportSession::where('provider_connection_key', $key)->whereKeyNot($record->id)->exists(), 409,
                'This connection is already linked to another request.');
            $firstConfirmation = ! $record->provider_started_at;
            $endedNow = ! $record->provider_ended_at && $connection['provider_ended_at'];
            $record->fill($connection);
            if (! $endedNow) {
                $record->provider_ended_at = $record->getOriginal('provider_ended_at');
            }
            $record->save();
            if ($firstConfirmation) RemoteSupport::audit('connection_verified', $record);
            if ($endedNow) RemoteSupport::audit('disconnect_verified', $record);
        });

        return back()->with('status', 'Updated from the RustDesk connection log.');
    }

    public function close(Device $device, RemoteSupportSession $session): RedirectResponse
    {
        abort_unless(RemoteSupport::enabled(), 404);

        DB::transaction(function () use ($device, $session) {
            $current = Device::lockForUpdate()->findOrFail($device->id);
            $open = RemoteSupport::open($current)->whereKey($session->id)->lockForUpdate()->firstOrFail();
            abort_unless($open->requested_by === auth()->id(), 403);
            $open->update(['status' => 'closed', 'closed_at' => now()]);
            RemoteSupport::audit('closed', $open);
        });

        return redirect()->route('admin.devices.remote-support', $device)->with('status', 'Dashboard request closed.');
    }
}
