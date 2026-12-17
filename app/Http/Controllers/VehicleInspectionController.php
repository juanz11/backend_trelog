<?php

namespace App\Http\Controllers;

use App\Models\Vehicle;
use App\Models\VehicleInspection;
use App\Services\VehicleInspectionService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class VehicleInspectionController extends Controller
{
    public function __construct(private VehicleInspectionService $service) {}

    /** Inspecciones del chofer autenticado, más reciente primero. */
    public function index(Request $request): JsonResponse
    {
        return response()->json(
            VehicleInspection::with('items')
                ->where('driver_id', $request->user()->id)
                ->latest('submitted_at')
                ->get()
        );
    }

    /** Lista de inspecciones para Web Operations (drivers.manage). */
    public function opsIndex(): JsonResponse
    {
        return response()->json(
            VehicleInspection::with(['items', 'driver:id,name', 'vehicle:id,label,plate', 'signature'])
                ->latest('submitted_at')
                ->limit(100)
                ->get()
        );
    }

    /** Detalle de una inspección para Web Operations (drivers.manage). */
    public function opsShow(VehicleInspection $inspection): JsonResponse
    {
        return response()->json(
            $inspection->load(['items', 'driver:id,name', 'vehicle:id,label,plate', 'signature'])
        );
    }

    /** Estado actual del vehículo del chofer: hold activo + última inspección. */
    public function status(Request $request): JsonResponse
    {
        $held = $this->service->heldVehicleFor($request->user());
        $last = VehicleInspection::where('driver_id', $request->user()->id)
            ->latest('submitted_at')
            ->first();

        return response()->json([
            'safety_hold' => $held !== null,
            'vehicle' => $held ? ['id' => $held->id, 'label' => $held->label, 'plate' => $held->plate] : null,
            'reason' => $held?->safety_hold_reason,
            'held_at' => $held?->safety_hold_at?->toIso8601String(),
            'last_inspection_id' => $last?->id,
            'last_inspection_at' => $last?->submitted_at?->toIso8601String(),
        ]);
    }

    /**
     * Recibe la inspección pre-viaje: 4 fotos del vehículo (frente, trasera,
     * laterales), odómetro inicial, checklist de 14 ítems y firma del chofer.
     * Un ítem crítico pone el vehículo en Safety Hold automáticamente.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'route_id' => ['nullable', 'integer', 'exists:routes,id'],
            'odometer_start' => ['required', 'integer', 'min:0'],
            'photo_front' => ['required', 'image', 'max:8192'],
            'photo_rear' => ['required', 'image', 'max:8192'],
            'photo_left' => ['required', 'image', 'max:8192'],
            'photo_right' => ['required', 'image', 'max:8192'],
            'items' => ['required'],
            'signature' => ['required_without:signature_base64', 'nullable', 'image', 'max:4096'],
            'signature_base64' => ['required_without:signature', 'nullable', 'string', 'max:6000000'],
        ]);

        $items = $data['items'];
        if (is_string($items)) {
            $items = json_decode($items, true);
        }
        if (! is_array($items)) {
            return response()->json(['message' => 'El checklist (items) debe ser un arreglo válido.'], 422);
        }

        $driver = $request->user();
        $vehicle = isset($data['vehicle_id'])
            ? Vehicle::findOrFail($data['vehicle_id'])
            : $driver->driverProfile?->vehicles()->first();

        if (! $vehicle) {
            return response()->json(['message' => 'El chofer no tiene un vehículo asignado.'], 422);
        }
        abort_if($vehicle->driverProfile?->user_id !== $driver->id, 403);
        abort_if($vehicle->safety_hold, 423, 'Este vehículo está en Safety Hold: ' . ($vehicle->safety_hold_reason ?? 'defecto crítico pendiente'));

        try {
            $inspection = $this->service->submit(
                $driver,
                $vehicle,
                $items,
                [
                    'photo_front' => $request->file('photo_front'),
                    'photo_rear' => $request->file('photo_rear'),
                    'photo_left' => $request->file('photo_left'),
                    'photo_right' => $request->file('photo_right'),
                ],
                $request->file('signature') ?? ($data['signature_base64'] ?? null),
                (int) $data['odometer_start'],
                $data['route_id'] ?? null,
            );
        } catch (DomainException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'id' => $inspection->id,
            'vehicle_id' => $inspection->vehicle_id,
            'has_critical_defect' => $inspection->has_critical_defect,
            'safety_hold' => $inspection->has_critical_defect,
            'submitted_at' => $inspection->submitted_at?->toIso8601String(),
            'items' => $inspection->items->map(fn ($i) => [
                'key' => $i->key,
                'status' => $i->status,
                'notes' => $i->notes,
            ]),
        ], 201);
    }
}
