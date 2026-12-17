<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

#[Fillable(['driver_profile_id', 'label', 'plate', 'cargo_capacity', 'ownership', 'company_vehicle_id', 'safety_hold', 'safety_hold_reason', 'safety_hold_at'])]
class Vehicle extends Model
{
    protected function casts(): array
    {
        return [
            'safety_hold' => 'boolean',
            'safety_hold_at' => 'datetime',
        ];
    }

    public function driverProfile(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class);
    }

    public function companyVehicle(): BelongsTo
    {
        return $this->belongsTo(CompanyVehicle::class);
    }

    public function compartments(): HasMany
    {
        return $this->hasMany(Compartment::class);
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(VehicleInspection::class);
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }
}
