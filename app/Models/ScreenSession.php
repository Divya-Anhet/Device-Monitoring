<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class ScreenSession extends Model
{
    use HasFactory;

    public const STATUS_LABELS = [
        'requested' => 'Waiting for employee approval',
        'active' => 'Viewing',
        'denied' => 'Denied',
        'ended' => 'Ended',
        'expired' => 'Expired',
        'failed' => 'Failed',
    ];

    public const END_REASON_LABELS = [
        'admin_stopped' => 'Stopped by administrator',
        'employee_stopped' => 'Stopped by employee',
        'timeout' => 'Approval timed out',
        'max_duration' => 'Maximum duration reached',
        'device_offline' => 'Device went offline',
        'lock_active' => 'Device locked by administrator',
        'agent_stopped' => 'Agent stopped',
        'indicator_unavailable' => 'Sharing indicator unavailable',
        'approval_scope_changed' => 'Device assignment or authorization changed',
    ];

    protected $fillable = [
        'device_id',
        'requested_by',
        'status',
        'requires_consent',
        'end_reason',
        'requested_at',
        'responded_at',
        'started_at',
        'ended_at',
        'last_frame_at',
        'frame_count',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'responded_at' => 'datetime',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'last_frame_at' => 'datetime',
            'frame_count' => 'integer',
            'requires_consent' => 'boolean',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['requested', 'active'], true);
    }

    public function frameStoragePath(): string
    {
        return "screen-frames/{$this->id}.jpg";
    }

    public function deleteFrameFile(): void
    {
        $path = $this->frameStoragePath();
        if (Storage::disk('local')->exists($path)) {
            Storage::disk('local')->delete($path);
        }
    }

    public function closeSession(string $status, ?string $endReason = null): void
    {
        $this->update([
            'status' => $status,
            'end_reason' => $endReason,
            'ended_at' => $this->ended_at ?? now(),
        ]);

        $this->deleteFrameFile();
    }

    public function secondsRemaining(): ?int
    {
        if ($this->status !== 'active' || ! $this->started_at) {
            return null;
        }

        $maxDuration = (int) config('monitoring.screen_view.max_duration', 900);
        $elapsed = max(0, now()->getTimestamp() - $this->started_at->getTimestamp());

        return max(0, $maxDuration - $elapsed);
    }

    public function durationSeconds(): ?int
    {
        if (! $this->started_at) {
            return null;
        }

        $end = $this->ended_at ?? now();

        return max(0, $end->getTimestamp() - $this->started_at->getTimestamp());
    }

    protected function statusLabel(): Attribute
    {
        return Attribute::get(fn () => self::STATUS_LABELS[$this->status] ?? ucfirst((string) $this->status));
    }

    protected function endReasonLabel(): Attribute
    {
        return Attribute::get(function () {
            if (! $this->end_reason) {
                return null;
            }

            return self::END_REASON_LABELS[$this->end_reason] ?? ucfirst(str_replace('_', ' ', (string) $this->end_reason));
        });
    }
}
