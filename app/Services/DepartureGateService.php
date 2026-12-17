<?php

namespace App\Services;

use App\Models\CustodySession;
use App\Models\Manifest;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleInspection;

/**
 * Prerequisitos para iniciar ruta: check-in del día, firma de custodia de
 * llaves, inspección pre-viaje del vehículo y verificación de carga del
 * manifiesto — todo sin bloqueos de seguridad (Safety Hold).
 */
class DepartureGateService
{
    public const MISSING_CHECKIN = 'check_in';
    public const MISSING_CUSTODY = 'custodia';
    public const MISSING_INSPECTION = 'inspeccion';
    public const MISSING_LOAD = 'carga';
    public const MISSING_SAFETY_HOLD = 'safety_hold';

    public function __construct(private ManifestService $manifests) {}

    /**
     * Devuelve los prerequisitos faltantes ([] = puede salir).
     * $vehicle: la unidad de la ruta (null si no aplica / no se pudo resolver).
     * $manifest: cuando el inicio es de un manifiesto, exige carga completa.
     */
    public function missing(User $driver, ?Vehicle $vehicle = null, ?Manifest $manifest = null): array
    {
        $missing = [];

        // 1. Check-in de turno de hoy
        if (! $driver->driverProfile?->last_check_in_at?->isToday()) {
            $missing[] = self::MISSING_CHECKIN;
        }

        // 2. Custodia de llaves: sesiones con el ítem aún en el compartimento
        //    (sealed/open = retiro no confirmado con firma)
        $pendingCustody = CustodySession::where('driver_id', $driver->id)
            ->whereIn('state', [CustodySession::STATE_SEALED, CustodySession::STATE_OPEN])
            ->exists();
        if ($pendingCustody) {
            $missing[] = self::MISSING_CUSTODY;
        }

        // 3. Inspección pre-viaje del vehículo (hoy) + Safety Hold
        if ($vehicle) {
            if ($vehicle->safety_hold) {
                $missing[] = self::MISSING_SAFETY_HOLD;
            }
            $inspected = VehicleInspection::where('vehicle_id', $vehicle->id)
                ->where('driver_id', $driver->id)
                ->whereDate('submitted_at', today())
                ->exists();
            if (! $inspected) {
                $missing[] = self::MISSING_INSPECTION;
            }
        }

        // 4. Verificación de carga del manifiesto
        if ($manifest) {
            $status = $this->manifests->loadStatus(
                $manifest->fresh('handoverScans', 'details')
            );
            if (! $status['completo']) {
                $missing[] = self::MISSING_LOAD;
            }
        }

        return $missing;
    }

    /** Resuelve el vehículo del chofer para una ruta (por FK o por única unidad). */
    public function vehicleForDriver(User $driver, ?Vehicle $explicit = null): ?Vehicle
    {
        if ($explicit) {
            return $explicit;
        }

        return Vehicle::whereHas(
            'driverProfile',
            fn ($q) => $q->where('user_id', $driver->id)
        )->first();
    }
}
