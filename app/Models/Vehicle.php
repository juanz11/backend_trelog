<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

#[Fillable(['driver_profile_id', 'label', 'plate', 'cargo_capacity', 'ownership', 'company_vehicle_id'])]
class Vehicle extends Model
{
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

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }
}
