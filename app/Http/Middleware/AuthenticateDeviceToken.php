<?php

namespace App\Http\Middleware;

use App\Models\Device;
use Closure;
use Illuminate\Http\Request;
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
            return response()->json([
                'message' => 'Unauthorized. Invalid device authentication token.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        if ($device->isRevoked()) {
            return response()->json([
                'message' => 'Forbidden. This device enrollment has been revoked by the administrator.',
            ], Response::HTTP_FORBIDDEN);
        }

        if (! $device->isEnrolled()) {
            return response()->json([
                'message' => 'Forbidden. Device is not in an enrolled state.',
            ], Response::HTTP_FORBIDDEN);
        }

        // Keep last seen timestamp and client IP fresh
        $device->update([
            'last_seen_at' => now(),
            'ip_address' => $request->ip(),
        ]);

        $request->attributes->set('device', $device);

        return $next($request);
    }
}
