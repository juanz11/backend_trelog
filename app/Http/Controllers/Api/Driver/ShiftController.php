<?php

namespace App\Http\Controllers\Api\Driver;

use App\Http\Controllers\Controller;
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
}
