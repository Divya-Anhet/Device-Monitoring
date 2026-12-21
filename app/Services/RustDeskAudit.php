<?php

namespace App\Services;

use App\Models\RemoteSupportSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class RustDeskAudit
{
    public static function available(): bool
    {
        $parts = parse_url((string) config('monitoring.remote_support.audit_url'));

        return filled(config('monitoring.remote_support.audit_token'))
            && ($parts['scheme'] ?? null) === 'https'
            && isset($parts['host'])
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['query']) && ! isset($parts['fragment'])
            && in_array($parts['path'] ?? '', ['', '/'], true);
    }

    public function connection(RemoteSupportSession $session, string $controllerId): ?array
    {
        abort_unless(self::available(), 404);
        $earliest = $session->handed_off_at->timestamp;
        $latest = min($earliest + 180, now()->timestamp);

        try {
            $response = Http::acceptJson()
                ->withToken(config('monitoring.remote_support.audit_token'))
                ->withoutRedirecting()
                ->connectTimeout(3)->timeout(5)
                ->get(rtrim(config('monitoring.remote_support.audit_url'), '/').'/api/audits/conn', [
                    'remote' => $session->peer_id,
                    'local' => $controllerId,
                    'conn_type' => 0,
                    'created_at' => CarbonImmutable::createFromTimestampUTC($earliest)->format('Y-m-d H:i:s.000'),
                    'pageSize' => 20,
                    'current' => 1,
                ]);
        } catch (ConnectionException) {
            abort(503, 'Could not reach RustDesk Server Pro.');
        }

        $rows = $response->json('data');
        abort_unless($response->ok() && is_array($rows), 503, 'RustDesk audit records are unavailable.');

        $matches = [];
        foreach ($rows as $row) {
            if (! is_array($row) || (string) ($row['remote'] ?? '') !== $session->peer_id
                || (string) ($row['local'] ?? '') !== $controllerId
                || ! in_array($row['conn_type'] ?? null, [0, '0'], true)) {
                continue;
            }

            $start = filter_var($row['created_at'] ?? null, FILTER_VALIDATE_INT);
            if ($start === false || $start < $earliest || $start > $latest) {
                continue;
            }
            $end = filter_var($row['end_time'] ?? 0, FILTER_VALIDATE_INT);
            if ($end === false || ($end !== 0 && ($end < $start || $end > now()->timestamp))) {
                continue;
            }

            $key = hash('sha256', implode(':', [$session->peer_id, $controllerId, $start]));
            if ($session->provider_connection_key && $session->provider_connection_key !== $key) {
                continue;
            }
            $matches[] = [
                'provider_connection_key' => $key,
                'controller_peer_id' => $controllerId,
                'provider_started_at' => CarbonImmutable::createFromTimestampUTC($start)->setTimezone(config('app.timezone')),
                'provider_ended_at' => $end === 0 ? null : CarbonImmutable::createFromTimestampUTC($end)->setTimezone(config('app.timezone')),
            ];
        }

        abort_if(count($matches) > 1, 409, 'Multiple RustDesk connections match this handoff.');

        return $matches[0] ?? null;
    }
}
