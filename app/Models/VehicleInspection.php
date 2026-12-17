<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['driver_id', 'vehicle_id', 'delivery_route_id', 'odometer_start', 'photo_front_path', 'photo_rear_path', 'photo_left_path', 'photo_right_path', 'signature_id', 'has_critical_defect', 'submitted_at'])]
class VehicleInspection extends Model
{
    protected $appends = ['photo_urls'];

    public function getPhotoUrlsAttribute(): array
    {
        return collect([
            'photo_front' => $this->photo_front_path,
            'photo_rear' => $this->photo_rear_path,
            'photo_left' => $this->photo_left_path,
            'photo_right' => $this->photo_right_path,
        ])->map(fn ($path) => $path ? url('storage/' . $path) : null)->all();
    }

    protected function casts(): array
    {
        return [
            'has_critical_defect' => 'boolean',
            'submitted_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(VehicleInspectionItem::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(DeliveryRoute::class, 'delivery_route_id');
    }

    public function signature(): BelongsTo
    {
        return $this->belongsTo(Signature::class);
    }
}
