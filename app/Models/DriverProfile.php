<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class DriverProfile extends Model
{
    protected $fillable = ['user_id', 'driver_id', 'initials', 'vehicle', 'hub', 'shift', 'available', 'last_check_in_at'];

    protected $appends = ['safety_hold', 'safety_hold_reason'];

    protected function casts(): array
    {
        return [
            'available' => 'boolean',
            'last_check_in_at' => 'datetime',
        ];
    }

    public function getSafetyHoldAttribute(): bool
    {
        return $this->vehicles->contains('safety_hold', true);
    }

    public function getSafetyHoldReasonAttribute(): ?string
    {
        return $this->vehicles->firstWhere('safety_hold', true)?->safety_hold_reason;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }
}
