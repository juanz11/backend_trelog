<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['vehicle_inspection_id', 'key', 'status', 'notes'])]
class VehicleInspectionItem extends Model
{
    public const STATUS_OK = 'ok';
    public const STATUS_MINOR = 'minor';
    public const STATUS_CRITICAL = 'critical';

    public const STATUSES = [self::STATUS_OK, self::STATUS_MINOR, self::STATUS_CRITICAL];

    public const ITEM_KEYS = [
        'tires',
        'brakes',
        'lights',
        'mirrors',
        'fluids',
        'fuel_battery',
        'odometer',
        'safety_equipment',
        'cargo_area',
        'prior_damage',
        'documents',
        'steering',
        'seatbelts',
        'wipers',
    ];

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(VehicleInspection::class, 'vehicle_inspection_id');
    }
}
