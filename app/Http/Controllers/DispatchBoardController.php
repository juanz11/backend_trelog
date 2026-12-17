<?php

namespace App\Http\Controllers;

use App\Models\CustodyLog;
use App\Models\CustodySession;
use App\Models\DeliveryRoute;
use App\Models\DriverProfile;
use App\Models\Manifest;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleInspection;
use Illuminate\Http\JsonResponse;

/**
 * Centro de control en vivo: KPIs operativos + tabla de estado por chofer.
 * El estado se deriva de custodia, inspección, manifiesto y ruta — sin
 * tabla de estados propia; el panel lo consulta por polling.
 */
class DispatchBoardController extends Controller
{
    public function index(): JsonResponse
    {
        $today = today();

        // Choferes con actividad relevante hoy.
        $driverIds = collect()
            ->merge(Manifest::whereIn('status', [Manifest::STATUS_ASIGNADO, Manifest::STATUS_EN_RUTA, Manifest::STATUS_EN_SOLICITUD_TRASPASO])
                ->whereNotNull('driver_id')->pluck('driver_id'))
            ->merge(DeliveryRoute::whereDate('updated_at', $today)->pluck('driver_id'))
            ->merge(DriverProfile::whereDate('last_check_in_at', $today)->pluck('user_id'))
            ->merge(CustodySession::whereDate('updated_at', $today)->pluck('driver_id'))
            ->unique()
            ->values();

        $drivers = User::whereIn('id', $driverIds)
            ->with(['driverProfile.vehicles'])
            ->get();

        $rows = [];
        $pendingInspections = 0;

        foreach ($drivers as $driver) {
            $profile = $driver->driverProfile;
            $manifest = Manifest::where('driver_id', $driver->id)
                ->whereIn('status', [Manifest::STATUS_ASIGNADO, Manifest::STATUS_EN_RUTA, Manifest::STATUS_EN_SOLICITUD_TRASPASO])
                ->latest('updated_at')
                ->first();
            $vehicle = $manifest?->vehicle ?? $profile?->vehicles->first();

            $checkedIn = (bool) $profile?->last_check_in_at?->isToday();
            $inspectedToday = $vehicle && VehicleInspection::where('vehicle_id', $vehicle->id)
                ->where('driver_id', $driver->id)
                ->whereDate('submitted_at', $today)
                ->exists();
            $pendingCustody = CustodySession::where('driver_id', $driver->id)
                ->whereIn('state', [CustodySession::STATE_SEALED, CustodySession::STATE_OPEN])
                ->count();
            $returnedToday = CustodySession::where('driver_id', $driver->id)
                ->where('state', CustodySession::STATE_RETURNED)
                ->whereDate('updated_at', $today)
                ->exists();
            $routeActive = DeliveryRoute::where('driver_id', $driver->id)
                ->where('status', 'In progress')
                ->exists();

            if ($checkedIn && ! $inspectedToday && $vehicle) {
                $pendingInspections++;
            }

            [$statusKey, $detail] = match (true) {
                $vehicle?->safety_hold => [
                    'bloqueo_seguridad',
                    $vehicle->safety_hold_reason ?? 'Safety Hold',
                ],
                $manifest?->status === Manifest::STATUS_EN_RUTA || $routeActive => [
                    'en_ruta',
                    $manifest?->code ?? '',
                ],
                $pendingCustody > 0 => ['llave_pendiente', (string) $pendingCustody],
                $checkedIn && ! $inspectedToday => ['inspeccionando', ''],
                $returnedToday => ['devuelto', ''],
                $checkedIn => ['disponible', ''],
                default => ['sin_actividad', ''],
            };

            $rows[] = [
                'driver_id' => $driver->id,
                'driver_name' => $driver->name,
                'driver_code' => $profile?->driver_id,
                'hub' => $profile?->hub,
                'vehicle_label' => $vehicle?->label,
                'vehicle_plate' => $vehicle?->plate,
                'status_key' => $statusKey,
                'detail' => $detail,
                'manifest_code' => $manifest?->code,
                'checked_in' => $checkedIn,
                'inspected' => $inspectedToday,
            ];
        }

        usort($rows, fn ($a, $b) => strcmp($a['driver_name'], $b['driver_name']));

        return response()->json([
            'kpis' => [
                'drivers_assigned' => Manifest::whereIn('status', [Manifest::STATUS_ASIGNADO, Manifest::STATUS_EN_RUTA])
                    ->whereNotNull('driver_id')->distinct()->count('driver_id'),
                'keys_delivered' => CustodyLog::whereDate('recorded_at', $today)
                    ->where('action', CustodyLog::ACTION_REMOVED)->count(),
                'pending_inspections' => $pendingInspections,
                'vehicles_unavailable' => Vehicle::where('safety_hold', true)->count(),
            ],
            'rows' => $rows,
        ]);
    }
}
