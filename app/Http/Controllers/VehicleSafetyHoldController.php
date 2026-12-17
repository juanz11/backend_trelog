<?php

namespace App\Http\Controllers;

use App\Models\Vehicle;
use App\Services\VehicleInspectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VehicleSafetyHoldController extends Controller
{
    public function __construct(private VehicleInspectionService $service) {}

    /**
     * Operations: libera el Safety Hold de un vehículo una vez resuelto el
     * defecto crítico reportado en la inspección pre-viaje.
     */
    public function update(Request $request, Vehicle $vehicle): JsonResponse
    {
        $data = $request->validate([
            'release' => ['required', 'boolean'],
        ]);

        if ($data['release']) {
            $vehicle = $this->service->release($vehicle);
        } else {
            $vehicle->forceFill(['safety_hold' => true])->save();
        }

        return response()->json([
            'id' => $vehicle->id,
            'label' => $vehicle->label,
            'plate' => $vehicle->plate,
            'safety_hold' => $vehicle->safety_hold,
        ]);
    }
}
