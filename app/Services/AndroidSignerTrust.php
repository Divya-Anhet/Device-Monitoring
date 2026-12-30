<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AndroidSignerTrust
{
    public static function configured(string $organization): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($value) => is_string($value) ? strtolower($value) : '',
            (array) config('android_management.trusted_signers.'.$organization, [])
        ), fn ($value) => preg_match('/\A[0-9a-f]{64}\z/D', $value))));
    }

    public static function decisions(string $organization): Collection
    {
        return DB::table('android_signer_decisions')->where('organization_id', $organization)
            ->pluck('approved', 'fingerprint')->map(fn ($value) => (bool) $value);
    }

    public static function trusted(string $organization, ?string $fingerprint): bool
    {
        return self::status($organization, $fingerprint) === 'approved';
    }

    public static function status(string $organization, ?string $fingerprint): string
    {
        if (! $fingerprint || ! preg_match('/\A[0-9a-f]{64}\z/D', $fingerprint)) {
            return 'not_approved';
        }
        $decision = self::decisions($organization)->get($fingerprint);

        return match ($decision) {
            true => 'approved',
            false => 'revoked',
            default => in_array($fingerprint, self::configured($organization), true) ? 'approved' : 'not_approved',
        };
    }
}
