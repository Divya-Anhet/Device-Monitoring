<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\RemoteSupportSession;
use App\Services\RemoteSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DeviceRemoteSupportController extends Controller
{
    public function respond(Request $request, RemoteSupportSession $session): JsonResponse
    {
        abort_unless(RemoteSupport::enabled(), 404);
        $data = $request->validate(['allow' => ['required', 'boolean']]);
        $authenticated = $request->get('device');
        abort_unless($session->device_id === $authenticated->id, 403);

        return DB::transaction(function () use ($authenticated, $session, $data) {
            $device = Device::lockForUpdate()->findOrFail($authenticated->id);
            abort_unless($device->api_token_hash === $authenticated->api_token_hash, 401);
            abort_if(RemoteSupport::unavailableReason($device) !== null, 422, 'The device is no longer ready.');
            $open = RemoteSupport::open($device)->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $status = $data['allow'] ? 'approved' : 'denied';
            if ($open->status === $status) {
                return response()->json(['status' => $status]);
            }
            abort_unless($open->status === 'requested', 409, 'The request already has a decision.');
            $open->update([
                'status' => $status,
                'responded_at' => now(),
                'closed_at' => $status === 'denied' ? now() : null,
            ]);
            RemoteSupport::audit($status, $open);

            return response()->json(['status' => $status]);
        });
    }
}
