<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class AndroidManagementEnrollment extends Model
{
    public const INVENTORY_REFRESH_MINUTES = 5;

    public const STANDARD_MONITORING = 'standard_monitoring';

    protected $primaryKey = 'device_id';

    public $incrementing = false;

    protected $fillable = [
        'device_id', 'organization_id', 'state', 'identity_hash', 'ticket_hash',
        'ticket_expires_at', 'ticket_issued_by', 'capabilities', 'reported_at',
    ];

    protected $hidden = ['identity_hash', 'ticket_hash'];

    protected function casts(): array
    {
        return [
            'ticket_expires_at' => 'datetime',
            'reported_at' => 'datetime',
            'capabilities' => 'array',
            'inventory_synced_at' => 'datetime',
            'inventory_refresh_requested_at' => 'datetime',
            'inventory_refresh_completed_at' => 'datetime',
        ];
    }

    public function pendingInventoryRefresh(): ?string
    {
        return $this->inventory_refresh_requested_at?->gt(now()->subMinutes(self::INVENTORY_REFRESH_MINUTES))
            && $this->inventory_refresh_completed_at === null ? $this->inventory_refresh_id : null;
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function permits(?User $admin): bool
    {
        return $admin?->isSuperAdmin() && DB::table('android_management_memberships')
            ->where('organization_id', $this->organization_id)
            ->where('user_id', $admin->id)
            ->exists();
    }

    public function isStandardMonitoring(): bool
    {
        return $this->state === self::STANDARD_MONITORING;
    }

    public function acceptsTicket(string $hash): bool
    {
        return ! $this->isStandardMonitoring() && $this->state !== 'revoked' && $this->ticket_hash !== null && hash_equals($this->ticket_hash, $hash)
            && $this->ticket_expires_at?->isFuture()
            && $this->permits(User::find($this->ticket_issued_by));
    }
}
