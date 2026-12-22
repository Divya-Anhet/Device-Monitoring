<?php

namespace App\Models;

use Database\Factories\AuditLogFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class AuditLog extends Model
{
    /** @use HasFactory<AuditLogFactory> */
    use HasFactory;

    public $timestamps = false;

    public const ACTION_LABELS = [
        'admin_login' => 'Admin logged in',
        'admin_logout' => 'Admin logged out',
        'admin_login_failed' => 'Failed login attempt',
        'employee_created' => 'Employee created',
        'employee_updated' => 'Employee updated',
        'employee_status_toggled' => 'Employee status changed',
        'employee.delete' => 'Employee deleted',
        'device_provisioned' => 'Device provisioned',
        'device_enrolled' => 'Device enrolled',
        'device_enrollment_reset' => 'Device enrollment reset',
        'device_reassigned' => 'Device reassigned',
        'device_revoked' => 'Device access revoked',
        'device_uninstalled' => 'Agent uninstalled',
        'command_issued' => 'Remote command issued',
        'command_completed' => 'Remote command completed',
        'device.lock' => 'Device locked by admin',
        'device.unlock' => 'Device unlocked by admin',
        'device.restart' => 'Device restart requested',
        'device.wipe' => 'Device wipe requested',
        'device.install_app' => 'Managed app install requested',
        'device.uninstall_app' => 'Managed app uninstall requested',
        'managed_app.created' => 'Managed app added to catalog',
        'managed_app.deleted' => 'Managed app removed from catalog',
        'policy.created' => 'Policy profile created',
        'policy.updated' => 'Policy profile updated',
        'policy.assigned' => 'Policy profile assigned',
        'policy.deleted' => 'Policy profile deleted',
        'device.offline_unlock_code' => 'Offline unlock code generated',
        'device.offline_unlock' => 'Device unlocked offline via challenge code',
        'device.offline_unlock_relock' => 'Offline unlock overridden by newer admin lock',
        'screen.request' => 'Screen view requested',
        'screen.allow' => 'Screen view approved',
        'screen.deny' => 'Screen view denied',
        'screen.stop' => 'Screen view stopped by admin',
        'screen.end' => 'Screen view ended',
        'remote_session.requested' => 'Remote control requested',
        'remote_session.awaiting_approval' => 'Remote control awaiting employee approval',
        'remote_session.approved' => 'Remote control approved by employee',
        'remote_session.active' => 'Remote control session active',
        'remote_session.denied' => 'Remote control denied by employee',
        'remote_session.ended' => 'Remote control session ended',
        'remote_session.timeout' => 'Remote control request timed out',
        'remote_session.failed' => 'Remote control session failed',
        'consent.accepted' => 'Employee accepted monitoring consent',
        'consent.revoked' => 'Admin revoked device consent',
        'tamper.alert' => 'Security / tamper alert raised',
        'tamper.acknowledged' => 'Security / tamper alert acknowledged',
        'device_offline' => 'Device went offline',
        'revoked_device_attempt' => 'Revoked device tried to connect',
    ];

    protected $fillable = [
        'user_id',
        'action',
        'target_type',
        'target_id',
        'ip_address',
        'meta',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function target(): MorphTo
    {
        return $this->morphTo('target', 'target_type', 'target_id');
    }

    /**
     * Batch-load polymorphic targets (and device for DeviceCommand) to prevent N+1 queries.
     */
    public static function preloadTargets(Collection $logs): void
    {
        $eloquentLogs = new EloquentCollection($logs->filter(fn ($l) => $l instanceof self && $l->target_type && $l->target_id)->all());
        if ($eloquentLogs->isEmpty()) {
            return;
        }

        $grouped = $eloquentLogs->groupBy('target_type');
        $resolvedByKey = [];

        foreach ($grouped as $targetType => $group) {
            if (! is_string($targetType) || ! class_exists($targetType) || ! is_subclass_of($targetType, Model::class)) {
                continue;
            }

            $ids = $group->pluck('target_id')->unique()->values();
            $query = $targetType::query()->whereIn((new $targetType)->getKeyName(), $ids);

            if ($targetType === DeviceCommand::class) {
                $query->with('device');
            } elseif ($targetType === ScreenSession::class) {
                $query->with('device');
            }

            $models = $query->get()->keyBy(fn (Model $m) => $m->getKey());
            foreach ($models as $id => $model) {
                $resolvedByKey["{$targetType}|{$id}"] = $model;
            }
        }

        foreach ($eloquentLogs as $log) {
            $key = "{$log->target_type}|{$log->target_id}";
            $log->setRelation('target', $resolvedByKey[$key] ?? null);
        }
    }

    protected function actionLabel(): Attribute
    {
        return Attribute::get(function () {
            $action = (string) $this->action;

            return self::ACTION_LABELS[$action] ?? Str::headline($action);
        });
    }

    protected function targetLabel(): Attribute
    {
        return Attribute::get(function () {
            if (! $this->target_type) {
                return null;
            }

            $fallback = class_basename($this->target_type) . ' #' . $this->target_id;
            $target = $this->target;

            if (! $target) {
                return $fallback;
            }

            if ($target instanceof Employee) {
                return "{$target->name} ({$target->employee_id})";
            }

            if ($target instanceof Device) {
                return "{$target->name} ({$target->device_uid})";
            }

            if ($target instanceof User) {
                return $target->email ? "{$target->name} ({$target->email})" : $target->name;
            }

            if ($target instanceof DeviceCommand) {
                if ($target->device) {
                    return Str::upper((string) $target->type) . " → {$target->device->name} ({$target->device->device_uid})";
                }

                return 'Command #' . $target->id;
            }

            if ($target instanceof ScreenSession) {
                if ($target->device) {
                    return "Screen View → {$target->device->name} ({$target->device->device_uid})";
                }

                return 'Screen Session #' . $target->id;
            }

            return $fallback;
        });
    }

    /**
     * Format metadata into readable Key: Value entries while hiding redundant IDs.
     *
     * @return Attribute<array<int, array{label: string, value: string}>, never>
     */
    protected function formattedMeta(): Attribute
    {
        return Attribute::get(function () {
            $meta = $this->meta;
            if (! is_array($meta) || empty($meta)) {
                return [];
            }

            $hiddenKeys = ['device_id', 'user_id', 'target_id'];

            if ($this->target_type === Employee::class) {
                $hiddenKeys = array_merge($hiddenKeys, ['employee_id', 'name']);
            } elseif ($this->target_type === Device::class) {
                $hiddenKeys = array_merge($hiddenKeys, ['device_uid', 'name']);
            } elseif ($this->target_type === User::class) {
                $hiddenKeys = array_merge($hiddenKeys, ['email']);
            } elseif ($this->target_type === DeviceCommand::class && $this->target?->device) {
                $hiddenKeys = array_merge($hiddenKeys, ['device_uid']);
            } elseif ($this->target_type === ScreenSession::class && $this->target?->device) {
                $hiddenKeys = array_merge($hiddenKeys, ['device_uid']);
            }

            $keyLabels = [
                'hardware_uuid' => 'Hardware UUID',
                'ip_address' => 'IP address',
                'device_uid' => 'Device UID',
                'previous_employee_id' => 'Previous employee ID',
                'new_employee_id' => 'New employee ID',
                'admin_name' => 'Admin',
            ];

            $valueLabels = [
                'active' => 'Active',
                'inactive' => 'Inactive',
                'windows' => 'Windows',
                'android' => 'Android',
                'lock' => 'Lock',
                'unlock' => 'Unlock',
                'restart' => 'Restart',
                'success' => 'Success',
                'failed' => 'Failed',
                'pending' => 'Pending',
                'sent' => 'Sent',
                'revoked_token' => 'Revoked token',
                'unknown_token' => 'Unknown token',
            ];

            $entries = [];
            foreach ($meta as $key => $val) {
                if (in_array((string) $key, $hiddenKeys, true) || $val === null || $val === '') {
                    continue;
                }

                $label = $keyLabels[$key] ?? Str::of((string) $key)->replace('_', ' ')->lower()->ucfirst()->toString();

                if (is_bool($val)) {
                    $formattedVal = $val ? 'Yes' : 'No';
                } elseif (is_array($val)) {
                    $formattedVal = json_encode($val);
                } else {
                    $strVal = (string) $val;
                    $formattedVal = $valueLabels[strtolower($strVal)] ?? $strVal;
                }

                $entries[] = [
                    'label' => $label,
                    'value' => $formattedVal,
                ];
            }

            return $entries;
        });
    }
}
