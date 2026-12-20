<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['driver_id', 'report_date', 'check_in_at', 'check_out_at', 'shift_minutes', 'manifests_total', 'manifests_completed', 'odometer_start', 'odometer_end', 'km_driven', 'fuel_battery_level', 'inspections_count', 'inspections_critical', 'custody_removed', 'custody_returned', 'custody_manual', 'undelivered_count', 'payload'])]
class ShiftReport extends Model
{
    protected function casts(): array
    {
        return [
            'report_date' => 'date',
            'check_in_at' => 'datetime',
            'check_out_at' => 'datetime',
            'payload' => 'array',
        ];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }
}
