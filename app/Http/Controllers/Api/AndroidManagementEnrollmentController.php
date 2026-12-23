<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AndroidManagementEnrollment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AndroidManagementEnrollmentController extends Controller
{
    public function prepare(Request $request): JsonResponse
    {
        abort_unless(config('android_management.enabled'), 404);
        abort_unless($request->isSecure(), 403);
        $data = $request->validate(['enrollment_token' => ['required', 'string', 'regex:/^DPC-[a-zA-Z0-9]{48}$/D']]);
        $hash = hash('sha256', $data['enrollment_token']);
        $management = AndroidManagementEnrollment::with('device')->where('ticket_hash', $hash)->first();
        abort_unless($management?->acceptsTicket($hash) && ! $management->device->isRevoked(), 401, 'Invalid or expired management enrollment ticket.');

        return response()->json(['organization_id' => $management->organization_id])
            ->header('Cache-Control', 'no-store, private');
    }
}
