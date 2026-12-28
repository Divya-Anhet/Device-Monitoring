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

        $scope = DB::transaction(function () use ($request, $uid, $token) {
            $device = Device::where('device_uid', $uid)->lockForUpdate()->first();
            abort_unless(
                $device?->isEnrolled() && $device->employee_id && $device->api_token_hash && $device->browser_token_hash
                && hash_equals($device->browser_token_hash, $device->hashBrowserToken($token)),
                401
            );

            $scope = null;
            if ($device->platform === 'android') {
                $assignment = $device->assignments()->whereNull('ended_at')->latest('id')->value('id');
                $scope = hash_hmac('sha256', "android-browser:{$device->device_uid}:{$device->employee_id}:{$assignment}", (string) config('app.key'));
                $expectedScope = $request->header('X-Browser-Queue-Scope');
                abort_if($expectedScope !== null && ! hash_equals($scope, $expectedScope), 409, 'Browser reporting assignment changed.');
            }

            $data = $request->validate([
                'events' => ['present', 'array', 'list', 'max:50'],
                'events.*' => ['required', 'array:event_id,type,source,occurred_at,url,page_title,file_name,download_url,mime_type,file_size,download_status'],
                'events.*.event_id' => ['required', 'uuid', 'distinct:ignore_case'],
                'events.*.type' => ['required', Rule::in(['visit', 'download'])],
                'events.*.source' => ['sometimes', 'nullable', Rule::in(['work_browser', 'shared_downloads', 'extension'])],
                'events.*.occurred_at' => ['required', 'date_format:Y-m-d\TH:i:s.v\Z'],
                'events.*.url' => ['required_if:events.*.type,visit', 'prohibited_if:events.*.type,download', 'url:http,https', 'max:4096', 'regex:~^https?://[^/?#@]+(?:/[^?#]*)?$~i'],
                'events.*.page_title' => ['sometimes', 'nullable', 'prohibited_if:events.*.type,download', 'string', 'max:255'],
                'events.*.file_name' => ['required_if:events.*.type,download', 'prohibited_if:events.*.type,visit', 'string', 'max:255', 'not_regex:~[/\\\\]~'],
                'events.*.download_url' => ['sometimes', 'nullable', 'prohibited_if:events.*.type,visit', 'url:http,https', 'max:4096', 'regex:~^https?://[^/?#@]+(?:/[^?#]*)?$~i'],
                'events.*.mime_type' => ['sometimes', 'nullable', 'prohibited_if:events.*.type,visit', 'string', 'max:127'],
                'events.*.file_size' => ['sometimes', 'nullable', 'prohibited_if:events.*.type,visit', 'integer', 'min:0'],
                'events.*.download_status' => ['sometimes', 'nullable', 'prohibited_if:events.*.type,visit', Rule::in(['completed', 'failed'])],
            ]);

            if ($data['events'] === []) {
                return $scope;
            }

            $rows = [];
            foreach ($data['events'] as $event) {
                $fileName = $event['file_name'] ?? null;
                $extension = $fileName && ! (str_starts_with($fileName, '.') && substr_count($fileName, '.') === 1)
                    ? pathinfo($fileName, PATHINFO_EXTENSION)
                    : '';

                $source = $event['source'] ?? 'work_browser';
                $pageTitle = isset($event['page_title']) && trim((string) $event['page_title']) !== ''
                    ? trim((string) $event['page_title'])
                    : null;
                $mimeType = isset($event['mime_type']) && trim((string) $event['mime_type']) !== ''
                    ? trim((string) $event['mime_type'])
                    : null;

                $rows[] = [
                    'device_id' => $device->id,
                    'employee_id' => $device->employee_id,
                    'event_id' => strtolower($event['event_id']),
                    'type' => $event['type'],
                    'source' => $source,
                    'occurred_at' => CarbonImmutable::parse($event['occurred_at'])->utc()->toDateTimeString(),
                    'url' => $event['url'] ?? null,
                    'page_title' => $pageTitle,
                    'download_url' => $event['download_url'] ?? null,
                    'file_name' => $fileName,
                    'file_extension' => $extension === '' ? null : mb_strtolower($extension),
                    'mime_type' => $mimeType,
                    'file_size' => array_key_exists('file_size', $event) && $event['file_size'] !== null ? (int) $event['file_size'] : null,
                    'download_status' => $event['download_status'] ?? null,
                ];
            }

            DB::table('device_browser_events')->upsert($rows, ['device_id', 'event_id'], ['event_id']);

            return $scope;
        });

        $response = response()->noContent();
        if ($scope !== null) {
            $response->headers->set('X-Browser-Queue-Scope', $scope);
        }

        return $response;
    }
}
