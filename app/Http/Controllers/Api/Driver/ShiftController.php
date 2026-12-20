<?php

namespace App\Http\Controllers\Api\Driver;

use App\Http\Controllers\Controller;
use App\Models\CustodySession;
use App\Models\DriverProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShiftController extends Controller
{
    /**
     * Check-in de inicio de turno: valida la identidad del chofer (token
     * sanctum + rol driver), marca su disponibilidad operativa y registra
     * la hora. Idempotente: repetir el check-in solo actualiza la marca.
     */
    public function checkIn(Request $request): JsonResponse
    {
        $driver = $request->user();

        $profile = $driver->driverProfile ?? new DriverProfile(['user_id' => $driver->id]);
        $profile->available = true;
        $profile->last_check_in_at = now();
        $profile->save();

        return response()->json([
            'user' => $driver->fresh('driverProfile'),
            'checked_in_at' => $profile->last_check_in_at->toIso8601String(),
            'message' => 'Turno iniciado.',
        ]);
    }


    /**
     * Cierre de turno: exige que no queden ítems bajo custodia del chofer
     * (la llave debe haberse devuelto al locker antes de cerrar). Marca
     * la hora de salida y deja al chofer como no disponible.
     */
    public function checkOut(Request $request): JsonResponse
    {
        $driver = $request->user();

        $open = CustodySession::where('driver_id', $driver->id)
            ->whereIn('state', [
                CustodySession::STATE_OPEN,
                CustodySession::STATE_IN_POSSESSION,
                CustodySession::STATE_RETURN_OPEN,
            ])
            ->count();

        if ($open > 0) {
            return response()->json([
                'message' => 'Tienes ítems sin devolver al locker.',
                'pending_custody' => $open,
            ], 422);
        }

        $profile = $driver->driverProfile ?? new DriverProfile(['user_id' => $driver->id]);
        $profile->available = false;
        $profile->last_check_out_at = now();
        $profile->save();

        $report = app(\App\Services\ShiftReportService::class)->generate($driver);

        return response()->json([
            'user' => $driver->fresh('driverProfile'),
            'checked_out_at' => $profile->last_check_out_at->toIso8601String(),
            'shift_report_id' => $report->id,
            'message' => 'Turno cerrado.',
        ]);
    }
}