<?php

namespace App\Services;

/**
 * Computes offline challenge-response unlock codes using per-device HMAC-SHA256 secrets.
 *
 * Production upgrade note: Replace symmetric HMAC-SHA256 with Ed25519 asymmetric signing
 * so only the central server holds the private signing key while endpoints verify unlock
 * challenges locally using an embedded public key.
 */
class OfflineUnlockService
{
    /**
     * Generate a 64-character hex device secret for HMAC challenge verification.
     */
    public static function generateSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Derive an 8-digit numeric response via RFC-4226 dynamic truncation of HMAC-SHA256(challenge, secret) mod 10^8.
     */
    public static function generateCode(string $challenge, string $deviceSecret): string
    {
        $hmac = hash_hmac('sha256', $challenge, $deviceSecret, true);
        $offset = ord($hmac[31]) & 0x0F;

        $binary = ((ord($hmac[$offset]) & 0x7F) << 24)
            | ((ord($hmac[$offset + 1]) & 0xFF) << 16)
            | ((ord($hmac[$offset + 2]) & 0xFF) << 8)
            | (ord($hmac[$offset + 3]) & 0xFF);

        return str_pad((string) ($binary % 100000000), 8, '0', STR_PAD_LEFT);
    }
}
