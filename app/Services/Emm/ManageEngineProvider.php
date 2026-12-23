<?php

namespace App\Services\Emm;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class ManageEngineProvider implements EmmProvider
{
    private const CACHE_KEY = 'emm.manageengine.access_token';

    public function name(): string
    {
        return 'manageengine';
    }

    public function isConfigured(): bool
    {
        $cfg = config('emm.manageengine', []);

        return filled($cfg['base_url'] ?? null)
            && filled($cfg['accounts_url'] ?? null)
            && filled($cfg['client_id'] ?? null)
            && filled($cfg['client_secret'] ?? null)
            && filled($cfg['refresh_token'] ?? null);
    }

    public function supportedCapabilities(): array
    {
        return [
            'device_sync' => [
                'supported' => true,
                'status' => 'Confirmed (Docs)',
                'note' => 'GET /api/v1/mdm/devices',
            ],
            'passcode_policy' => [
                'supported' => true,
                'status' => 'Confirmed (Docs)',
                'note' => 'POST /api/v1/mdm/profiles/{id}/payloads/androidpasscodepolicy',
            ],
            'device_restrictions' => [
                'supported' => true,
                'status' => 'Confirmed (Docs)',
                'note' => 'POST /api/v1/mdm/profiles/{id}/payloads/androidrestrictionspolicy (camera/mic/unknown sources keys require live trial verification)',
            ],
            'kiosk_mode' => [
                'supported' => true,
                'status' => 'Confirmed (Docs)',
                'note' => 'POST /api/v1/mdm/profiles/{id}/payloads/androidkioskpolicy',
            ],
            'app_install_uninstall' => [
                'supported' => true,
                'status' => 'Confirmed (Docs)',
                'note' => 'POST/DELETE /api/v1/mdm/devices/{id}/apps',
            ],
            'app_blocklist' => [
                'supported' => true,
                'status' => 'Confirmed (Docs)',
                'note' => 'POST/DELETE /api/v1/mdm/blacklist/devices (requires ManageEngine app_group_ids)',
            ],
            'remote_lock' => [
                'supported' => true,
                'status' => 'Confirmed (Docs)',
                'note' => 'POST /api/v1/mdm/devices/{id}/actions/lock',
            ],
            'remote_wipe' => [
                'supported' => false,
                'status' => 'Unconfirmed / Gated',
                'note' => 'Requires live trial verification of exact action_name via GET /api/v1/mdm/devices/{id}/actions and EMM_WIPE_ENABLED=true',
            ],
            'per_app_permissions' => [
                'supported' => false,
                'status' => 'Unconfirmed',
                'note' => 'Exact REST payload schema for per-app runtime permissions is unconfirmed; marked Unsupported in dashboard until verified',
            ],
        ];
    }

    public function checkConnection(): array
    {
        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'message' => 'ManageEngine EMM credentials are not configured in .env.',
            ];
        }

        $res = $this->listDevices();
        if (! $res['ok']) {
            return [
                'ok' => false,
                'message' => $res['message'] ?? 'Failed to connect to ManageEngine MDM API.',
            ];
        }

        return [
            'ok' => true,
            'message' => 'Connected to ManageEngine MDM Cloud API.',
            'device_count' => count($res['devices']),
        ];
    }

    public function listDevices(): array
    {
        $res = $this->safeGet('/api/v1/mdm/devices');
        if (! $res['ok']) {
            return ['ok' => false, 'devices' => [], 'message' => $res['message']];
        }

        $devices = $res['data']['devices'] ?? $res['data']['device_list'] ?? [];

        return [
            'ok' => true,
            'devices' => is_array($devices) ? $devices : [],
        ];
    }

    public function createProfile(string $name, ?string $description = null): array
    {
        $res = $this->mutatingPost('/api/v1/mdm/profiles', array_filter([
            'profile_name' => $name,
            'profile_description' => $description,
            'platform_type' => 2, // Android
        ], fn ($v) => ! is_null($v)));

        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['message']];
        }

        $profileId = (string) ($res['data']['profile_id'] ?? $res['data']['id'] ?? '');
        if ($profileId === '') {
            return ['ok' => false, 'message' => 'ManageEngine did not return a profile_id.'];
        }

        return ['ok' => true, 'profile_id' => $profileId];
    }

    public function addPasscodePayload(string $profileId, array $payload): array
    {
        return $this->mutatingPost("/api/v1/mdm/profiles/{$profileId}/payloads/androidpasscodepolicy", $payload);
    }

    public function addRestrictionsPayload(string $profileId, array $payload): array
    {
        return $this->mutatingPost("/api/v1/mdm/profiles/{$profileId}/payloads/androidrestrictionspolicy", $payload);
    }

    public function addKioskPayload(string $profileId, array $payload): array
    {
        return $this->mutatingPost("/api/v1/mdm/profiles/{$profileId}/payloads/androidkioskpolicy", $payload);
    }

    public function publishProfile(string $profileId): array
    {
        return $this->mutatingPost("/api/v1/mdm/profiles/{$profileId}/publish", []);
    }

    public function assignProfileToDevice(string $externalDeviceId, string $profileId): array
    {
        return $this->mutatingPost("/api/v1/mdm/devices/{$externalDeviceId}/profiles", [
            'profile_ids' => [(string) $profileId],
        ]);
    }

    public function assignProfileToGroup(string $externalGroupId, string $profileId): array
    {
        return $this->mutatingPost("/api/v1/mdm/groups/{$externalGroupId}/profiles", [
            'profile_ids' => [(string) $profileId],
        ]);
    }

    public function listGroups(): array
    {
        $res = $this->safeGet('/api/v1/mdm/groups');
        if (! $res['ok']) {
            return ['ok' => false, 'groups' => [], 'message' => $res['message']];
        }

        $groups = $res['data']['groups'] ?? [];

        return [
            'ok' => true,
            'groups' => is_array($groups) ? $groups : [],
        ];
    }

    public function removeProfileFromDevice(string $externalDeviceId, string $profileId): array
    {
        return $this->mutatingDelete("/api/v1/mdm/devices/{$externalDeviceId}/profiles/{$profileId}");
    }

    public function getDeviceProfiles(string $externalDeviceId): array
    {
        $res = $this->safeGet("/api/v1/mdm/devices/{$externalDeviceId}/profiles");
        if (! $res['ok']) {
            return ['ok' => false, 'profiles' => [], 'message' => $res['message']];
        }

        $profiles = $res['data']['profiles'] ?? [];

        return [
            'ok' => true,
            'profiles' => is_array($profiles) ? $profiles : [],
        ];
    }

    public function installApps(string $externalDeviceId, array $appIds): array
    {
        return $this->mutatingPost("/api/v1/mdm/devices/{$externalDeviceId}/apps", [
            'app_ids' => array_values($appIds),
        ]);
    }

    public function uninstallApps(string $externalDeviceId, array $appIds): array
    {
        return $this->mutatingDelete("/api/v1/mdm/devices/{$externalDeviceId}/apps", [
            'app_ids' => array_values($appIds),
        ]);
    }

    public function blocklistAppsOnDevice(string $externalDeviceId, array $appGroupIds): array
    {
        return $this->mutatingPost('/api/v1/mdm/blacklist/devices', [
            'resource_ids' => [(string) $externalDeviceId],
            'app_group_ids' => array_values($appGroupIds),
        ]);
    }

    public function unblockAppsOnDevice(string $externalDeviceId, array $appGroupIds): array
    {
        return $this->mutatingDelete('/api/v1/mdm/blacklist/devices', [
            'resource_ids' => [(string) $externalDeviceId],
            'app_group_ids' => array_values($appGroupIds),
        ]);
    }

    public function lockDevice(string $externalDeviceId): array
    {
        return $this->mutatingPost("/api/v1/mdm/devices/{$externalDeviceId}/actions/lock", []);
    }

    public function wipeDevice(string $externalDeviceId, string $actionName = 'complete_wipe'): array
    {
        $safeAction = preg_replace('/[^a-z0-9_]/i', '', $actionName) ?: 'complete_wipe';

        return $this->mutatingPost("/api/v1/mdm/devices/{$externalDeviceId}/actions/{$safeAction}", []);
    }

    /**
     * Safe GET request with bounded retries for transient errors / 429s.
     *
     * @return array{ok: bool, status?: int, data: array<string, mixed>, message?: string}
     */
    protected function safeGet(string $path): array
    {
        return $this->send('GET', $path, [], allowRetry: true);
    }

    /**
     * Mutating POST request — NEVER automatically retried (prevents duplicate lock/wipe/install).
     *
     * @return array{ok: bool, status?: int, data: array<string, mixed>, message?: string}
     */
    protected function mutatingPost(string $path, array $body): array
    {
        return $this->send('POST', $path, $body, allowRetry: false);
    }

    /**
     * Mutating DELETE request — NEVER automatically retried.
     *
     * @return array{ok: bool, status?: int, data: array<string, mixed>, message?: string}
     */
    protected function mutatingDelete(string $path, array $body = []): array
    {
        return $this->send('DELETE', $path, $body, allowRetry: false);
    }

    /**
     * @return array{ok: bool, status?: int, data: array<string, mixed>, message?: string}
     */
    protected function send(string $method, string $path, array $body, bool $allowRetry): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'data' => [], 'message' => 'ManageEngine EMM credentials are not configured.'];
        }

        $token = $this->accessToken();
        if (! $token) {
            return ['ok' => false, 'data' => [], 'message' => 'Failed to obtain Zoho OAuth access token.'];
        }

        $baseUrl = config('emm.manageengine.base_url');
        $timeout = max(3, (int) config('emm.manageengine.timeout_seconds', 15));
        $retryTimes = $allowRetry ? max(0, (int) config('emm.manageengine.retry_times', 2)) : 0;

        try {
            $client = $this->buildClient($token, $timeout, $retryTimes);
            $url = $baseUrl . $path;

            /** @var Response $response */
            $response = match ($method) {
                'GET' => $client->get($url),
                'POST' => $client->post($url, $body),
                'DELETE' => $client->delete($url, $body),
            };

            if ($response->status() === 401) {
                Cache::forget(self::CACHE_KEY);
            }

            if ($response->status() === 429) {
                $retryAfter = $response->header('Retry-After') ?: '60';

                return [
                    'ok' => false,
                    'status' => 429,
                    'data' => [],
                    'message' => "ManageEngine API rate limit reached (retry after {$retryAfter}s).",
                ];
            }

            if (! $response->successful()) {
                $json = $response->json();
                $errorMsg = is_array($json)
                    ? ($json['error_description'] ?? $json['message'] ?? $json['error'] ?? "HTTP {$response->status()}")
                    : "HTTP {$response->status()}";

                return [
                    'ok' => false,
                    'status' => $response->status(),
                    'data' => is_array($json) ? $json : [],
                    'message' => (string) $errorMsg,
                ];
            }

            $json = $response->json();

            return [
                'ok' => true,
                'status' => $response->status(),
                'data' => is_array($json) ? $json : [],
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'data' => [],
                'message' => 'EMM HTTP error: ' . $e->getMessage(),
            ];
        }
    }

    protected function buildClient(string $token, int $timeout, int $retryTimes): PendingRequest
    {
        $client = Http::timeout($timeout)
            ->acceptJson()
            ->withHeaders([
                'Authorization' => 'Zoho-oauthtoken ' . $token,
            ]);

        if ($retryTimes > 0) {
            $client = $client->retry($retryTimes, 250, function (\Throwable $exception) {
                return $exception instanceof \Illuminate\Http\Client\ConnectionException;
            }, throw: false);
        }

        return $client;
    }

    protected function accessToken(): ?string
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $cfg = config('emm.manageengine', []);
        try {
            $response = Http::asForm()
                ->timeout(max(3, (int) ($cfg['timeout_seconds'] ?? 15)))
                ->post(($cfg['accounts_url'] ?? 'https://accounts.zoho.com') . '/oauth/v2/token', [
                    'refresh_token' => $cfg['refresh_token'],
                    'client_id' => $cfg['client_id'],
                    'client_secret' => $cfg['client_secret'],
                    'grant_type' => 'refresh_token',
                ]);

            if (! $response->successful()) {
                return null;
            }

            $token = $response->json('access_token');
            if (! is_string($token) || $token === '') {
                return null;
            }

            $ttl = max(60, min(3000, ((int) $response->json('expires_in', 3600)) - 120));
            Cache::put(self::CACHE_KEY, $token, $ttl);

            return $token;
        } catch (\Throwable) {
            return null;
        }
    }
}
