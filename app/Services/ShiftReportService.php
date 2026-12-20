<?php

namespace App\Services;

use App\Models\CustodyLog;
use App\Models\Manifest;
use App\Models\PostTripReport;
use App\Models\ShiftReport;
use App\Models\User;
use App\Models\VehicleInspection;

/**
 * Consolida el turno del chofer al hacer check-out: tiempos, kilómetros,
 * combustible/batería, inspecciones y eventos de custodia del día en un
 * reporte inmutable consultable por Operations.
 */
class ShiftReportService
{
    public function generate(User $driver): ShiftReport
    {
        $checkIn = $driver->driverProfile?->last_check_in_at;
        $from = $checkIn?->copy()->startOfDay() ?? today();

        $inspections = VehicleInspection::where('driver_id', $driver->id)
            ->where('submitted_at', '>=', $from)
            ->get();

        $postTrip = PostTripReport::where('driver_id', $driver->id)
            ->where('submitted_at', '>=', $from)
            ->latest('submitted_at')
            ->first();

        $custody = CustodyLog::where('driver_id', $driver->id)
            ->where('recorded_at', '>=', $from)
            ->get();

        $manifests = Manifest::where('driver_id', $driver->id)
            ->whereIn('status', [
                Manifest::STATUS_ASIGNADO,
                Manifest::STATUS_EN_RUTA,
                Manifest::STATUS_COMPLETADO,
                Manifest::STATUS_COMPLETADO_CON_INCIDENCIAS,
                Manifest::STATUS_TRANSFERIDO,
            ])
            ->whereDate('updated_at', today())
            ->get();

        $closed = [
            Manifest::STATUS_COMPLETADO,
            Manifest::STATUS_COMPLETADO_CON_INCIDENCIAS,
            Manifest::STATUS_TRANSFERIDO,
        ];

        $odometerStart = $inspections->sortBy('submitted_at')->first()?->odometer_start;
        $odometerEnd = $postTrip?->odometer_end;

        return ShiftReport::create([
            'driver_id' => $driver->id,
            'report_date' => today(),
            'check_in_at' => $checkIn,
            'check_out_at' => now(),
            'shift_minutes' => $checkIn ? $checkIn->diffInMinutes(now()) : null,
            'manifests_total' => $manifests->count(),
            'manifests_completed' => $manifests->whereIn('status', $closed)->count(),
            'odometer_start' => $odometerStart,
            'odometer_end' => $odometerEnd,
            'km_driven' => ($odometerStart !== null && $odometerEnd !== null)
                ? max(0, $odometerEnd - $odometerStart)
                : null,
            'fuel_battery_level' => $postTrip?->fuel_battery_level,
            'inspections_count' => $inspections->count(),
            'inspections_critical' => $inspections->where('has_critical_defect', true)->count(),
            'custody_removed' => $custody->where('action', CustodyLog::ACTION_REMOVED)->count(),
            'custody_returned' => $custody->where('action', CustodyLog::ACTION_RETURNED)->count(),
            'custody_manual' => $custody->where('manual_release', true)->count(),
            'undelivered_count' => $postTrip?->undelivered_count ?? 0,
            'payload' => [
                'manifests' => $manifests->map(fn ($m) => [
                    'code' => $m->code, 'status' => $m->status,
                ])->all(),
                'inspections' => $inspections->map(fn ($i) => [
                    'id' => $i->id,
                    'at' => $i->submitted_at?->toIso8601String(),
                    'critical' => (bool) $i->has_critical_defect,
                    'odometer' => $i->odometer_start,
                ])->all(),
                'custody' => $custody->map(fn ($l) => [
                    'item' => $l->item_type,
                    'action' => $l->action,
                    'at' => $l->recorded_at?->toIso8601String(),
                    'manual' => (bool) $l->manual_release,
                    'hash' => $l->entry_hash,
                ])->all(),
                'post_trip' => $postTrip ? [
                    'id' => $postTrip->id,
                    'odometer_end' => $postTrip->odometer_end,
                    'fuel' => $postTrip->fuel_battery_level,
                    'new_damage' => (bool) $postTrip->new_damage,
                    'damage_note' => $postTrip->damage_note,
                    'undelivered' => $postTrip->undelivered_count,
                ] : null,
            ],
        ]);
    }
}
