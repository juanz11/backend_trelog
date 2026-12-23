<?php

namespace App\Http\Controllers\Api\Driver;

use App\Http\Controllers\Controller;
use App\Models\Shipment;
use App\Models\ShipmentRequest;
use App\Services\ShipmentDispatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShipmentController extends Controller
{
    /**
     * Statuses a driver is allowed to set from the app.
     */
    private const DRIVER_STATUSES = ['picked_up', 'in_transit', 'out_for_delivery', 'delivered', 'incident'];

    /**
     * Statuses that take a shipment out of the driver's active workload.
     */
    private const CLOSED_STATUSES = ShipmentDispatchService::CLOSED_STATUSES;

    public function __construct(private ShipmentDispatchService $dispatch)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $driver = $request->user();

        $assigned = Shipment::with('client:id,name,email')
            ->where('driver_id', $driver->id)
            ->orderByRaw("CASE WHEN status = 'delivered' THEN 1 ELSE 0 END asc")
            ->orderByDesc('created_at')
            ->get();

        $available = Shipment::with('client:id,name,email')
            ->with(['requests' => fn ($query) => $query
                ->whereIn('status', ['pending', 'approved'])
                ->orderByDesc('created_at')
            ])
            ->whereNull('driver_id')
            ->whereNotIn('status', self::CLOSED_STATUSES)
            ->orderByDesc('created_at')
            ->get();

        $requests = ShipmentRequest::with(['shipment.client:id,name,email'])
            ->where('driver_id', $driver->id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'assigned' => $assigned->map(fn ($s) => $this->present($s, $driver->id))->values(),
            'available' => $available->map(fn ($s) => $this->present($s, $driver->id))->values(),
            'requests' => $requests->map(fn ($r) => $this->presentRequest($r, true))->values(),
        ]);
    }

    public function show(Request $request, Shipment $shipment): JsonResponse
    {
        abort_if(
            $shipment->driver_id !== null && $shipment->driver_id !== $request->user()->id,
            403,
            'Este envío está asignado a otro conductor.'
        );

        return response()->json($this->present($shipment->load('client:id,name,email', 'stop'), $request->user()->id));
    }

    /**
     * Create a pending request to have operations assign an unassigned
     * shipment to this driver. The driver can no longer self-claim.
     */
    public function request(Request $request, Shipment $shipment): JsonResponse
    {
        $driver = $request->user();

        if ($shipment->driver_id !== null) {
            return response()->json(['message' => 'Este envío ya no está disponible.'], 409);
        }

        if (in_array($shipment->status, self::CLOSED_STATUSES, true)) {
            return response()->json(['message' => 'Este envío ya no está disponible.'], 409);
        }

        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:500'],
        ]);

        $existingActive = ShipmentRequest::where('shipment_id', $shipment->id)
            ->whereIn('status', ['pending', 'approved'])
            ->first();

        if ($existingActive) {
            if ($existingActive->driver_id !== $driver->id) {
                return response()->json([
                    'message' => 'Este envío ya tiene una solicitud activa de otro conductor.',
                ], 409);
            }
            return response()->json([
                'message' => 'Ya existe una solicitud para este envío.',
                'request' => $this->presentRequest($existingActive),
            ], 409);
        }

        $shipmentRequest = ShipmentRequest::create([
            'shipment_id' => $shipment->id,
            'driver_id' => $driver->id,
            'status' => 'pending',
            'message' => $data['message'] ?? null,
        ]);

        return response()->json([
            'message' => 'Solicitud enviada a operaciones.',
            'request' => $this->presentRequest($shipmentRequest),
        ], 201);
    }

    public function updateStatus(Request $request, Shipment $shipment): JsonResponse
    {
        $driver = $request->user();

        abort_if($shipment->driver_id !== $driver->id, 403, 'Este envío no está asignado a ti.');

        abort_if(
            in_array($shipment->status, self::CLOSED_STATUSES, true),
            422,
            'Este envío ya está cerrado.'
        );

        abort_if(
            $shipment->status === 'cancel_requested',
            422,
            'Este envío tiene una cancelación en revisión. Espera indicaciones de operaciones.'
        );

        $route = $shipment->stop?->route;
        $inProgressRoute = \App\Models\DeliveryRoute::where('driver_id', $driver->id)
            ->where('status', 'In progress')
            ->first();

        if ($inProgressRoute && $route && $route->id !== $inProgressRoute->id) {
            return response()->json([
                'message' => 'Tienes otra ruta en curso. Finalízala antes de cambiar esta.',
            ], 422);
        }

        $data = $request->validate([
            'status' => ['required', 'string', 'in:' . implode(',', self::DRIVER_STATUSES)],
            'notes' => ['nullable', 'string'],
        ]);

        $shipment = $this->dispatch->applyStatus($shipment, $data['status'], $data['notes'] ?? null);

        return response()->json($this->present($shipment, $driver->id));
    }

    private function present(Shipment $shipment, int $driverId): array
    {
        $request = $shipment->requests->first();
        return [
            'id' => $shipment->id,
            'tracking_number' => $shipment->tracking_number,
            'origin' => $shipment->origin,
            'destination' => $shipment->destination,
            'recipient_name' => $shipment->recipient_name,
            'recipient_phone' => $shipment->recipient_phone,
            'service_type' => $shipment->service_type,
            'pieces' => $shipment->pieces,
            'weight' => $shipment->weight,
            'status' => $shipment->status,
            'notes' => $shipment->notes,
            'fragile' => collect($shipment->packages ?: [])->contains(fn ($p) => ! empty($p['fragile'])),
            'packages' => $shipment->packages ?: [],
            'client_name' => $shipment->client?->name,
            'driver_id' => $shipment->driver_id,
            'assigned_at' => $shipment->assigned_at?->toIso8601String(),
            'created_at' => $shipment->created_at?->toIso8601String(),
            'stop_id' => $shipment->stop?->id,
            'request' => $request ? $this->presentRequest($request) : null,
            'is_my_request' => $request !== null && $request->driver_id === $driverId,
        ];
    }

    private function presentRequest(ShipmentRequest $shipmentRequest, bool $withShipment = false): array
    {
        $data = [
            'id' => $shipmentRequest->id,
            'shipment_id' => $shipmentRequest->shipment_id,
            'driver_id' => $shipmentRequest->driver_id,
            'status' => $shipmentRequest->status,
            'message' => $shipmentRequest->message,
            'review_notes' => $shipmentRequest->review_notes,
            'reviewed_at' => $shipmentRequest->reviewed_at?->toIso8601String(),
            'created_at' => $shipmentRequest->created_at?->toIso8601String(),
        ];
        if ($withShipment) {
            $data['shipment'] = [
                'id' => $shipmentRequest->shipment->id,
                'tracking_number' => $shipmentRequest->shipment->tracking_number,
                'origin' => $shipmentRequest->shipment->origin,
                'destination' => $shipmentRequest->shipment->destination,
                'recipient_name' => $shipmentRequest->shipment->recipient_name,
                'recipient_phone' => $shipmentRequest->shipment->recipient_phone,
                'service_type' => $shipmentRequest->shipment->service_type,
                'pieces' => $shipmentRequest->shipment->pieces,
                'weight' => $shipmentRequest->shipment->weight,
                'status' => $shipmentRequest->shipment->status,
                'client_name' => $shipmentRequest->shipment->client?->name,
            ];
        }
        return $data;
    }
}
