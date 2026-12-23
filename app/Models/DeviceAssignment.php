<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationDeviceScope;
use Database\Factories\DeviceAssignmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceAssignment extends Model
{
    use HasOrganizationDeviceScope;

    /** @use HasFactory<DeviceAssignmentFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'device_id',
        'employee_id',
        'previous_employee_id',
        'assigned_by',
        'assigned_at',
        'ended_at',
        'notes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /**
     * Get the device associated with this assignment.
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /**
     * Get the employee currently or newly assigned to the device.
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Get the previous employee from whom the device was reassigned.
     */
    public function previousEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'previous_employee_id');
    }

    /**
     * Get the administrative user who authorized this assignment.
     */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /**
     * Check if this assignment is currently active.
     */
    public function isActive(): bool
    {
        return is_null($this->ended_at);
    }
}
