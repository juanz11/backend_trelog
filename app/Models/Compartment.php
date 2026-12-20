<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['station_id', 'external_id', 'label', 'status', 'vehicle_id', 'manifest_id', 'blocked_reason', 'key_present', 'failed_attempts', 'last_failed_attempt_at'])]
class Compartment extends Model
{
    public const STATUS_AVAILABLE = 'available';
    public const STATUS_OCCUPIED = 'occupied';
    public const STATUS_SECURITY_BLOCKED = 'security_blocked';

    protected function casts(): array
    {
        return [
            'key_present' => 'boolean',
            'last_failed_attempt_at' => 'datetime',
        ];
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function manifest(): BelongsTo
    {
        return $this->belongsTo(Manifest::class);
    }

    public function accessCodes(): HasMany
    {
        return $this->hasMany(CompartmentAccessCode::class);
    }
}
