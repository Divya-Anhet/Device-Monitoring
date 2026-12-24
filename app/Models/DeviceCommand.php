<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationDeviceScope;
use Database\Factories\DeviceCommandFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceCommand extends Model
{
    use HasOrganizationDeviceScope;

    /** @use HasFactory<DeviceCommandFactory> */
    use HasFactory;

    public const TYPE_LABELS = [
        'android_app_action' => 'Android App Deployment',
        'android_policy_sync' => 'Android Policy Sync',
        'lock' => 'Lock Device',
        'unlock' => 'Unlock Device',
        'restart' => 'Restart Device',
        'start_remote_session' => 'Start Remote Control',
        'update_server_url' => 'Update Server URL',
        'wipe' => 'Wipe Device',
        'install_app' => 'Install Managed App',
        'uninstall_app' => 'Uninstall Managed App',
    ];

    protected $fillable = [
        'device_id',
        'type',
        'payload',
        'status',
        'issued_by',
        'result_message',
        'sent_at',
        'expires_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'sent_at' => 'datetime',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    protected function typeLabel(): Attribute
    {
        return Attribute::get(function () {
            $type = (string) $this->type;

            return self::TYPE_LABELS[$type] ?? ucfirst($type);
        });
    }
}
