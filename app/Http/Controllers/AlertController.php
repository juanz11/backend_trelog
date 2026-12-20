<?php

namespace App\Http\Controllers;

use App\Models\Compartment;
use App\Models\Station;
use App\Models\CustodySession;
use App\Models\Manifest;
use App\Models\DriverAlert;
use App\Models\Vehicle;
use App\Models\Quote;
use App\Models\Shipment;
use App\Models\ShipmentRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AlertController extends Controller
{
    public function index(): JsonResponse
    {
        $alerts = [];

        $pendingQuotes = Quote::where('status', 'pending')->get();

        foreach ($pendingQuotes as $quote) {
            $daysLeft = 3 - (int) now()->diffInDays($quote->created_at);

            if ($daysLeft > 0 && $daysLeft <= 2) {
                $alerts[] = [
                    'type' => 'warning',
                    'title' => 'Cotización por aprobar',
                    'message' => "La cotización QT-".str_pad($quote->id, 4, '0', STR_PAD_LEFT)." vence en {$daysLeft} día".($daysLeft === 1 ? '' : 's').".",
                    'reference' => 'QT-'.str_pad($quote->id, 4, '0', STR_PAD_LEFT),
                    'link' => '/quotes/'.$quote->id,
                    'created_at' => $quote->created_at,
                ];
            }
        }

        $sameDayRequests = ShipmentRequest::with(['shipment:id,tracking_number', 'client:id,name'])
            ->where('type', 'same_day')
            ->where('status', 'pending')
            ->get();

        foreach ($sameDayRequests as $req) {
            $tracking = $req->shipment->tracking_number ?? 'ENV-'.$req->shipment_id;
            $alerts[] = [
                'type' => 'warning',
                'title' => 'Envío de mismo día',
                'message' => "El cliente ".($req->client->name ?? 'N/D')." solicita entrega el mismo día para {$tracking}.",
                'reference' => $tracking,
                'link' => '/shipments/'.$req->shipment_id,
                'created_at' => $req->created_at,
            ];
        }

        $incompleteShipments = Shipment::where(function ($query) {
            $query->whereNull('recipient_phone')->orWhere('recipient_phone', '');
        })->get();

        foreach ($incompleteShipments as $shipment) {
            $alerts[] = [
                'type' => 'info',
                'title' => 'Dirección por confirmar',
                'message' => "Falta el teléfono del receptor en ".($shipment->tracking_number ?? 'ENV-'.$shipment->id).".",
                'reference' => $shipment->tracking_number ?? 'ENV-'.$shipment->id,
                'link' => '/shipments/'.$shipment->id,
                'created_at' => $shipment->created_at,
            ];
        }

        $blockedCompartments = Compartment::with('station:id,code,name,hub')
            ->where('status', Compartment::STATUS_SECURITY_BLOCKED)
            ->get();

        foreach ($blockedCompartments as $comp) {
            $alerts[] = [
                'type' => 'critical',
                'title' => 'Compartimento bloqueado por seguridad',
                'message' => ($comp->station ? "{$comp->station->code} · " : '')
                    . "{$comp->label}: " . ($comp->blocked_reason ?? 'Bloqueo de seguridad'),
                'reference' => ($comp->station?->code ?? 'ST') . "-{$comp->label}",
                'link' => '/stations',
                'created_at' => $comp->updated_at,
            ];
        }

        $heldVehicles = Vehicle::with('driverProfile.user:id,name')
            ->where('safety_hold', true)
            ->get();

        foreach ($heldVehicles as $vehicle) {
            $driver = $vehicle->driverProfile?->user?->name;
            $alerts[] = [
                'type' => 'critical',
                'title' => 'Vehículo en Safety Hold',
                'message' => trim("{$vehicle->label} ({$vehicle->plate})"
                    . ($driver ? " — {$driver}" : '') . ': '
                    . ($vehicle->safety_hold_reason ?? 'Defecto crítico reportado en inspección pre-viaje.')),
                'reference' => $vehicle->plate ?? 'VEH-'.$vehicle->id,
                'link' => '/fleet',
                'created_at' => $vehicle->safety_hold_at ?? $vehicle->updated_at,
            ];
        }


        $ttl = (int) config('lockers.heartbeat_ttl', 5);
        $offlineStations = Station::where('active', true)
            ->where(fn ($q) => $q
                ->whereNull('last_seen_at')
                ->orWhere('last_seen_at', '<', now()->subMinutes($ttl)))
            ->get();

        foreach ($offlineStations as $station) {
            $alerts[] = [
                'type' => 'critical',
                'title' => 'Estación sin conexión',
                'message' => "{$station->code} ({$station->name})"
                    . ($station->last_seen_at
                        ? ' sin heartbeat desde ' . $station->last_seen_at->diffForHumans()
                        : ' nunca reportó heartbeat')
                    . '. Habilitar contingencia manual.',
                'reference' => $station->code,
                'link' => '/stations',
                'created_at' => $station->last_seen_at ?? $station->updated_at,
            ];
        }

        $pendingKeys = CustodySession::with(['driver:id,name', 'compartment.station:id,code'])
            ->open()
            ->where(function ($q) {
                $q->whereHas('route', fn ($r) => $r->where('status', 'Completed'))
                    ->orWhere(function ($q2) {
                        $q2->whereNull('route_id')
                            ->whereNotIn('driver_id', Manifest::whereIn(
                                'status',
                                [Manifest::STATUS_ASIGNADO, Manifest::STATUS_EN_RUTA]
                            )->select('driver_id'));
                    });
            })
            ->get();

        foreach ($pendingKeys as $session) {
            $alerts[] = [
                'type' => 'critical',
                'title' => 'Llave pendiente de devolución',
                'message' => trim(($session->driver?->name ?? 'Chofer') . ' terminó ruta sin devolver '
                    . str_replace('_', ' ', $session->item_type)
                    . ($session->compartment ? " ({$session->compartment->station?->code} · {$session->compartment->label})" : '') . '.'),
                'reference' => 'CS-' . $session->id,
                'link' => '/',
                'created_at' => $session->last_event_at ?? $session->updated_at,
            ];
        }

        return response()->json(
            collect($alerts)->sortByDesc('created_at')->values()
        );
    }

    /**
     * Personal notifications for the authenticated user (client or driver).
     * Stored in driver_alerts, keyed by user id.
     */
    public function mine(Request $request): JsonResponse
    {
        $alerts = DriverAlert::where('driver_id', $request->user()->id)
            ->latest()
            ->limit(20)
            ->get(['id', 'title', 'body', 'read_at', 'created_at']);

        return response()->json($alerts);
    }

    /**
     * Mark one of the authenticated user's notifications as viewed.
     */
    public function markRead(Request $request, int $id): JsonResponse
    {
        DriverAlert::where('driver_id', $request->user()->id)
            ->where('id', $id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }
}
