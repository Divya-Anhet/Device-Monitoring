<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ManagedApp extends Model
{
    public const PROTECTED_AGENT_PACKAGES = [
        'com.company.deviceagent',
        'deviceagent',
        'devicemonitoringagent',
        'device monitoring agent',
        '{8d6e4a2c-9f3b-4e1c-b7d5-3a82f190e4d1}',
    ];

    protected $hidden = ['apk_path'];

    protected $fillable = [
        'organization_id',
        'version_code',
        'signer_sha256',
        'apk_path',
        'name',
        'platform',
        'package_id',
        'version',
        'download_url',
        'sha256',
        'silent_args',
        'created_by',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public static function isProtectedAgentPackage(?string $packageId): bool
    {
        if (! is_string($packageId)) {
            return false;
        }
        $normalized = strtolower(trim($packageId));

        return in_array($normalized, self::PROTECTED_AGENT_PACKAGES, true)
            || str_contains($normalized, 'com.company.deviceagent');
    }
}
