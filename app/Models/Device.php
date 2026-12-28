<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationDeviceScope;
use Database\Factories\DeviceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Device extends Model
{
    use HasOrganizationDeviceScope;

    /** @use HasFactory<DeviceFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'device_uid',
        'asset_code',
        'employee_id',
        'name',
        'zone',
        'location',
        'zone_id',
        'location_id',
        'browser_token_hash',
        'platform',
        'model',
        'hardware_uuid',
        'os_name',
        'os_version',
        'serial_number',
        'battery_level',
        'battery_status',
        'ram_total',
        'ram_used',
        'storage_total',
        'storage_used',
        'enrollment_token_hash',
        'enrollment_token_expires_at',
        'api_token_hash',
        'device_secret',
        'offline_grace_seconds',
        'fcm_token',
        'capabilities',
        'status',
        'locked_state',
        'admin_locked',
        'admin_locked_at',
        'admin_locked_by',
        'is_demo',
        'current_username',
        'ip_address',
        'enrolled_at',
        'last_seen_at',
        'uninstalled_at',
        'uninstall_acknowledged_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'enrollment_token_hash',
        'api_token_hash',
        'browser_token_hash',
        'device_secret',
    ];

    public function reportedScreenView(): bool
    {
        return $this->platform !== 'android' || ($this->capabilities['screen_view'] ?? false) === true;
    }

    public function reportedRemoteControl(): bool
    {
        return ($this->capabilities['remote_control'] ?? false) === true;
    }

    public function hasValidConsent(string $type = 'remote_control'): bool
    {
        $currentVersion = (int) config('monitoring.consent_version', 1);

        return $this->consents()
            ->where('consent_type', $type)
            ->where('version', $currentVersion)
            ->whereNull('revoked_at')
            ->exists();
    }

    public function supportsRestart(): bool
    {
        return $this->platform !== 'android' || ($this->capabilities['restart'] ?? false) === true;
    }

    public function issueStandardEnrollmentCode(): string
    {
        $code = 'ENROLL-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4));
        $this->update([
            'status' => 'pending',
            'api_token_hash' => null,
            'browser_token_hash' => null,
            'device_secret' => null,
            'enrollment_token_hash' => hash('sha256', $code),
            'enrollment_token_expires_at' => now()->addHours(48),
        ]);

        return $code;
    }

    public function hashBrowserToken(string $token): string
    {
        return hash_hmac('sha256', $token, $this->api_token_hash . ':' . $this->employee_id);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'battery_level' => 'integer',
            'capabilities' => 'array',
            'offline_grace_seconds' => 'integer',
            'device_secret' => 'encrypted',
            'locked_state' => 'boolean',
            'admin_locked' => 'boolean',
            'admin_locked_at' => 'datetime',
            'is_demo' => 'boolean',
            'enrollment_token_expires_at' => 'datetime',
            'enrolled_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'uninstalled_at' => 'datetime',
            'uninstall_acknowledged_at' => 'datetime',
        ];
    }

    /**
     * Get the employee that owns the device.
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function assignedZone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'zone_id');
    }

    public function assignedLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    /**
     * Get the administrator who locked the device.
     */
    public function adminLocker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_locked_by');
    }

    /**
     * Get the assignment history for this device.
     */
    public function assignments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(DeviceAssignment::class)->latest('assigned_at');
    }

    /**
     * Get the installed applications inventory for this device.
     */
    public function installedApplications(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(DeviceInstalledApplication::class)->orderBy('name');
    }

    /**
     * Get the activities recorded for this device.
     */
    public function activities(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(DeviceActivity::class)->latest('started_at');
    }

    /**
     * Get the commands issued for this device.
     */
    public function commands(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(DeviceCommand::class)->latest('created_at');
    }

    /**
     * Get status logs for this device.
     */
    public function statusLogs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(DeviceStatusLog::class)->latest('changed_at');
    }

    /**
     * Get authorized screen viewing sessions for this device.
     */
    public function screenSessions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ScreenSession::class)->latest('requested_at');
    }

    public function remoteSessions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RemoteSession::class);
    }

    public function consents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(DeviceConsent::class);
    }

    public function securityAlerts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SecurityAlert::class);
    }

    /**
     * Scope a query to search devices by name, UID, hardware UUID, serial, or employee.
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        if (blank($term)) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($term) {
            $q->where('devices.name', 'like', "%{$term}%")
              ->orWhere('devices.device_uid', 'like', "%{$term}%")
              ->orWhere('devices.asset_code', 'like', "%{$term}%")
              ->orWhere('devices.hardware_uuid', 'like', "%{$term}%")
              ->orWhere('devices.serial_number', 'like', "%{$term}%")
              ->orWhereHas('employee', function (Builder $eq) use ($term) {
                  $eq->where('name', 'like', "%{$term}%")
                     ->orWhere('email', 'like', "%{$term}%")
                     ->orWhere('employee_id', 'like', "%{$term}%");
              });
        });
    }

    /**
     * Check if device is enrolled.
     */
    public function isEnrolled(): bool
    {
        return $this->status === 'enrolled';
    }

    /**
     * Check if device is pending enrollment.
     */
    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    /**
     * Check if device is revoked.
     */
    public function isRevoked(): bool
    {
        return $this->status === 'revoked';
    }

    /**
     * Determine if the device is currently online (seen within configured threshold).
     */
    public function isOnline(): bool
    {
        if ($this->platform === 'android' && $this->uninstalled_at !== null) {
            return false;
        }

        $platform = $this->platform ?: 'windows';
        $offlineSeconds = (int) config(
            "monitoring.platform.{$platform}.offline_after_seconds",
            config('monitoring.offline_after_seconds', 60)
        );

        return $this->isEnrolled() && $this->last_seen_at && $this->last_seen_at->isAfter(now()->subSeconds($offlineSeconds));
    }

    /**
     * Determine if an enrolled device has been offline longer than the configured long-offline threshold.
     */
    public function isLongOffline(): bool
    {
        if (! $this->isEnrolled() || ! $this->last_seen_at || $this->isOnline()) {
            return false;
        }

        $hours = max(1, (int) config('monitoring.long_offline_hours', 24));

        return $this->last_seen_at->lte(now()->subHours($hours));
    }

    /**
     * Generate a unique device UID.
     */
    public static function generateUid(): string
    {
        do {
            $uid = 'DEV-' . strtoupper(Str::random(8));
        } while (static::where('device_uid', $uid)->exists());

        return $uid;
    }
}
