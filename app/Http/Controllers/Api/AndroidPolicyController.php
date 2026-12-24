<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AndroidKioskRecovery;
use App\Services\AndroidPolicySettings;
use App\Services\AndroidPolicySync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AndroidPolicyController extends Controller
{
    public function sync(Request $request, AndroidPolicySync $policies, AndroidKioskRecovery $recovery): JsonResponse
    {
        $this->authorizeRequest($request);
        $device = $request->attributes->get('device');
        $protocol = $request->integer('protocol');
        $extended = config('android_management.enterprise_apps_enabled') && in_array($protocol, [2, 3], true);
        $experience = $extended && config('android_management.experience_enabled') && $protocol === 3;
        $command = $policies->sync($device, $extended, $experience);
        $authorization = $experience ? $policies->withDevice($device, $recovery->authorization(...)) : null;

        return response()->json(['command' => $command] + ($experience ? ['kiosk_authorization' => $authorization] : []))
            ->header('Cache-Control', 'no-store, private');
    }

    public function result(Request $request, int $command, AndroidPolicySync $policies): Response
    {
        $this->authorizeRequest($request);
        $observations = AndroidPolicySync::DEFAULTS + AndroidPolicySettings::SECURITY
            + ['application_rules_applied' => false, 'runtime_permissions_applied' => false, 'kiosk_mode' => 'off'];
        $rules = [];
        foreach ($observations as $key => $value) {
            $rules['observed.'.$key] = [
                array_key_exists($key, AndroidPolicySync::DEFAULTS) ? 'present' : 'sometimes',
                'nullable', is_bool($value) ? 'boolean' : (is_int($value) ? 'integer' : 'in:off,single,multi'),
            ];
        }
        $data = $request->validate([
            'operation_failed' => ['required', 'boolean'],
            'observed' => ['required', 'array:'.implode(',', array_keys($observations))],
            'experience_errors' => ['sometimes', 'array', 'max:50'],
            'experience_errors.*' => ['string', 'max:140', 'regex:/^[A-Za-z0-9_.:-]+$/'],
            ...$rules,
        ]);
        $observed = [];
        foreach ($data['observed'] as $key => $value) {
            $observed[$key] = $value === null ? null : (is_bool($observations[$key]) ? (bool) $value
                : (is_int($observations[$key]) ? (int) $value : $value));
        }
        $policies->report($request->attributes->get('device'), $command, $observed, (bool) $data['operation_failed'], $data['experience_errors'] ?? []);

        return response()->noContent()->header('Cache-Control', 'no-store, private');
    }

    public function kioskExit(Request $request, AndroidPolicySync $policies, AndroidKioskRecovery $recovery): Response
    {
        $this->authorizeRequest($request);
        abort_unless(config('android_management.experience_enabled') && config('android_management.enterprise_apps_enabled'), 404);
        $data = $request->validate([
            'version_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'in:administrator,lease_expired,restarted,app_unavailable'],
        ]);
        $policies->withDevice($request->attributes->get('device'), fn ($enrollment) => $recovery->recordExit(
            $enrollment, (int) $data['version_id'], $data['reason']
        ));

        return response()->noContent();
    }

    private function authorizeRequest(Request $request): void
    {
        abort_unless(config('android_management.enabled') && config('android_management.policies_enabled'), 404);
        abort_unless($request->isSecure(), 403);
    }
}

