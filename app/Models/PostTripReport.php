<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['driver_id', 'vehicle_id', 'manifest_id', 'route_id', 'odometer_end', 'fuel_battery_level', 'new_damage', 'damage_note', 'damage_photo_path', 'undelivered_count', 'undelivered_note', 'signature_id', 'submitted_at'])]
class PostTripReport extends Model
{
    protected $appends = ['damage_photo_url'];

    protected function casts(): array
    {
        return [
            'new_damage' => 'boolean',
            'submitted_at' => 'datetime',
        ];
    }

    public function getDamagePhotoUrlAttribute(): ?string
    {
        return $this->damage_photo_path ? url('storage/' . $this->damage_photo_path) : null;
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function signature(): BelongsTo
    {
        return $this->belongsTo(Signature::class);
    }
}
