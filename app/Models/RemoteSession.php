<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationDeviceScope;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RemoteSession extends Model
{
    use HasOrganizationDeviceScope;

    use HasFactory;

    public const STATUS_LABELS = [
        'requested' => 'Requested',
        'awaiting_approval' => 'Waiting for approval',
        'active' => 'Active',
        'ended' => 'Ended',
        'denied' => 'Denied',
        'timeout' => 'Timed out',
        'failed' => 'Failed',
    ];

    public const OPEN_STATUSES = [
        'requested',
        'awaiting_approval',
        'active',
    ];

    protected $fillable = [
        'device_id',
        'admin_id',
        'rustdesk_id',
        'rustdesk_password',
        'status',
        'requested_at',
        'approved_at',
        'ended_at',
    ];

    protected $hidden = [
        'rustdesk_password',
    ];

    protected function casts(): array
    {
        return [
            'rustdesk_password' => 'encrypted',
            'requested_at' => 'datetime',
            'approved_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function durationSeconds(): ?int
    {
        $start = $this->approved_at ?? $this->requested_at;
        if (! $start) {
            return null;
        }

        $end = $this->ended_at ?? ($this->isOpen() ? now() : null);
        if (! $end) {
            return null;
        }

        return max(0, (int) $start->diffInSeconds($end));
    }

    protected function statusLabel(): Attribute
    {
        return Attribute::get(fn () => self::STATUS_LABELS[$this->status] ?? ucfirst((string) $this->status));
    }
}
