<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationDeviceScope;
use Illuminate\Database\Eloquent\Model;

class RemoteSupportSession extends Model
{
    use HasOrganizationDeviceScope;

    public const OPEN = ['requested', 'approved', 'handed_off'];

    protected $fillable = [
        'device_id', 'requested_by', 'scope', 'peer_id', 'status', 'expires_at',
        'responded_at', 'handed_off_at', 'closed_at', 'provider_connection_key',
        'controller_peer_id', 'provider_started_at', 'provider_ended_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'responded_at' => 'datetime',
            'handed_off_at' => 'datetime',
            'provider_started_at' => 'datetime',
            'provider_ended_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function requester(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
