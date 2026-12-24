<?php

namespace App\Http\Middleware;

use App\Models\Device;
use App\Services\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateDeviceToken
{
    /**
     * Handle an incoming request from an enrolled device agent.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (! $token) {
            return response()->json([
                'message' => 'Unauthorized. Missing device authentication bearer token.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $tokenHash = hash('sha256', $token);
        $device = Device::where('api_token_hash', $tokenHash)->first();

        if (! $device) {
            $this->logRevokedOrUnknownAttempt($request, null, 'unknown_token');

            return response()->json([
                'message' => 'Unauthorized. Invalid device authentication token.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        if ($device->isRevoked()) {
            $this->logRevokedOrUnknownAttempt($request, $device, 'revoked_token');

            return response()->json([
                'message' => 'Unauthorized. This device enrollment has been revoked.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        if (! $device->isEnrolled()) {
            return response()->json([
                'message' => 'Forbidden. Device is not in an enrolled state.',
            ], Response::HTTP_FORBIDDEN);
        }

        $wasOffline = ! $device->isOnline();

        // Keep last seen timestamp and client IP fresh
        $device->update([
            'last_seen_at' => now(),
            'ip_address' => $request->ip(),
        ]);

        $request->attributes->set('device', $device);
        $request->attributes->set('device_was_offline', $wasOffline);

        return $next($request);
    }

    /**
     * Log revoked or unknown token attempt with rate-limiting to prevent audit spam.
     */
    protected function logRevokedOrUnknownAttempt(Request $request, ?Device $device, string $reason): void
    {
        $ip = $request->ip();
        $cacheKey = 'audit_revoked_attempt_' . md5($ip . '_' . ($device?->id ?? 'unknown'));

        // Allow 1 audit log write per IP/device per 60 seconds
        if (! Cache::has($cacheKey)) {
            Cache::put($cacheKey, true, 60);

            AuditLogger::log('revoked_device_attempt', $device, [
                'reason' => $reason,
                'ip_address' => $ip,
                'user_agent' => $request->userAgent(),
                'path' => $request->path(),
            ]);
        }
    }
}
