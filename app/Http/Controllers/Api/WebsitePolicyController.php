<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WebsitePolicyState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WebsitePolicyController extends Controller
{
    public function sync(Request $request, WebsitePolicyState $state): JsonResponse
    {
        abort_unless($request->isSecure(), 403, 'Website policy synchronization requires HTTPS.');
        $device = $request->attributes->get('device');
        $scope = $device->platform === 'android' ? 'android_work_browser' : 'windows_browser_registry';
        $data = $request->validate([
            'revision' => ['required_with:status', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in(['applied', 'failed', 'unsupported', 'conflict'])],
            'scope' => ['required_with:status', Rule::in([$scope])],
            'events' => ['sometimes', 'array', 'max:50'],
            'events.*.id' => ['required', 'uuid'],
            'events.*.revision' => ['required', 'integer', 'min:1'],
            'events.*.decision' => ['required', Rule::in(['allowed', 'blocked'])],
            'events.*.host' => ['required', 'string', 'max:253', 'regex:/\A[a-z0-9-]+(?:[.][a-z0-9-]+)+\z/D'],
            'events.*.time' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', Rule::in(['unsupported_rule', 'external_policy', 'registry_unavailable', 'storage_error', 'no_supported_browser', 'verification_failed'])],
        ]);

        $observationKey = $request->header('X-Website-Reporting-Key');

        return DB::transaction(function () use ($device, $data, $state, $observationKey) {
            $organization = DB::table('website_managed_devices')->where('device_id', $device->id)->value('organization_id');
            if ($organization === null) {
                return response()->json(['website_policy' => null]);
            }
            $state->lock($organization);
            $snapshot = $state->snapshot($device);
            if (isset($data['status']) && $snapshot !== null && (int) $data['revision'] === $snapshot['revision']) {
                DB::table('website_managed_devices')->where('device_id', $device->id)->update([
                    'reported_revision' => $data['revision'],
                    'status' => $data['status'],
                    'scope' => $data['scope'],
                    'reason' => $data['reason'] ?? null,
                    'reported_at' => now(),
                ]);
            }

            $accepted = [];
            if ($device->platform === 'android' && $device->employee_id && is_string($observationKey) && $device->browser_token_hash
                && strlen($observationKey) <= 100 && hash_equals($device->browser_token_hash, $device->hashBrowserToken($observationKey))) {
                foreach ($data['events'] ?? [] as $event) {
                    if ($event['time'] > now()->addMinutes(5)->timestamp || $event['time'] < now()->subDays(7)->timestamp
                        || $event['revision'] > $snapshot['revision']) {
                        continue;
                    }
                    DB::table('website_access_events')->insertOrIgnore([
                        'device_id' => $device->id, 'organization_id' => $organization, 'event_id' => $event['id'],
                        'revision' => $event['revision'], 'decision' => $event['decision'], 'host' => $event['host'],
                        'policy_name' => (int) $event['revision'] === $snapshot['revision'] ? $snapshot['name'] : null,
                        'policy_version' => (int) $event['revision'] === $snapshot['revision'] ? $snapshot['version'] : null,
                        'observed_at' => \Illuminate\Support\Carbon::createFromTimestamp($event['time']),
                        'received_at' => now(),
                    ]);
                    $accepted[] = $event['id'];
                }
            }

            return response()->json(['website_policy' => $snapshot, 'accepted_events' => $accepted]);
        }, 3)->header('Cache-Control', 'no-store');
    }
}
