<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class BrowserActivityController extends Controller
{
    public function store(Request $request, string $uid): Response
    {
        $token = $request->bearerToken();
        abort_unless(is_string($token) && preg_match('/^browser_[a-zA-Z0-9]{48}$/D', $token), 401);

        DB::transaction(function () use ($request, $uid, $token) {
            $device = Device::where('device_uid', $uid)->lockForUpdate()->first();
            abort_unless(
                $device?->isEnrolled() && $device->employee_id && $device->api_token_hash && $device->browser_token_hash
                && hash_equals($device->browser_token_hash, $device->hashBrowserToken($token)),
                401
            );

            $data = $request->validate([
                'events' => ['present', 'array', 'list', 'max:50'],
                'events.*' => ['required', 'array:event_id,type,occurred_at,url,file_name'],
                'events.*.event_id' => ['required', 'uuid', 'distinct:ignore_case'],
                'events.*.type' => ['required', Rule::in(['visit', 'download'])],
                'events.*.occurred_at' => ['required', 'date_format:Y-m-d\TH:i:s.v\Z'],
                'events.*.url' => ['required_if:events.*.type,visit', 'prohibited_if:events.*.type,download', 'url:http,https', 'max:4096', 'regex:~^https?://[^/?#@]+(?:/[^?#]*)?$~i'],
                'events.*.file_name' => ['required_if:events.*.type,download', 'prohibited_if:events.*.type,visit', 'string', 'max:255', 'not_regex:~[/\\\\]~'],
            ]);

            if ($data['events'] === []) {
                return;
            }

            $rows = [];
            foreach ($data['events'] as $event) {
                $fileName = $event['file_name'] ?? null;
                $extension = $fileName && ! (str_starts_with($fileName, '.') && substr_count($fileName, '.') === 1)
                    ? pathinfo($fileName, PATHINFO_EXTENSION)
                    : '';

                $rows[] = [
                    'device_id' => $device->id,
                    'employee_id' => $device->employee_id,
                    'event_id' => strtolower($event['event_id']),
                    'type' => $event['type'],
                    'occurred_at' => CarbonImmutable::parse($event['occurred_at'])->utc()->toDateTimeString(),
                    'url' => $event['url'] ?? null,
                    'file_name' => $fileName,
                    'file_extension' => $extension === '' ? null : mb_strtolower($extension),
                ];
            }

            DB::table('device_browser_events')->upsert($rows, ['device_id', 'event_id'], ['event_id']);
        });

        return response()->noContent();
    }
}
