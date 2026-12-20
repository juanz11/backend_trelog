<?php

namespace App\Http\Controllers;

use App\Models\CompartmentAccessCode;
use App\Models\CustodyLog;
use App\Models\PostTripReport;
use App\Models\RouteAuditLog;
use App\Models\VehicleInspection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Trazabilidad unificada para auditoría/contratos: fusiona los logs de
 * custodia, códigos de acceso, inspecciones, reportes post-viaje y
 * eventos de ruta en un solo feed normalizado.
 */
class AuditTrailController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $type = $request->string('type')->toString();
        $driverId = $request->integer('driver_id') ?: null;
        $entries = collect();

        if (! $type || $type === 'custody') {
            CustodyLog::with(['driver:id,name', 'compartment:id,label', 'authorizedBy:id,name'])
                ->when($driverId, fn ($q) => $q->where('driver_id', $driverId))
                ->latest('recorded_at')->limit(200)->get()
                ->each(fn ($l) => $entries->push([
                    'ts' => $l->recorded_at?->toIso8601String(),
                    'type' => $l->manual_release ? 'custody_manual' : 'custody',
                    'actor' => $l->driver?->name,
                    'entity' => str_replace('_', ' ', $l->item_type),
                    'detail' => ($l->action === CustodyLog::ACTION_REMOVED ? 'Ítem retirado' : 'Ítem devuelto')
                        . ($l->compartment ? " · {$l->compartment->label}" : '')
                        . ($l->manual_release ? " · entrega manual autorizada por {$l->authorizedBy?->name}" : ''),
                    'reference' => 'CL-' . $l->id,
                    'hash' => $l->entry_hash,
                    'driver_id' => $l->driver_id,
                ]));
        }

        if (! $type || $type === 'access_code') {
            CompartmentAccessCode::with(['compartment:id,label,station_id', 'compartment.station:id,code', 'driver:id,name'])
                ->when($driverId, fn ($q) => $q->where('driver_id', $driverId))
                ->latest()->limit(200)->get()
                ->each(function ($c) use ($entries) {
                    $entity = ($c->compartment?->station?->code ?? 'ST') . ' · ' . ($c->compartment?->label ?? '');
                    $entries->push([
                        'ts' => $c->created_at?->toIso8601String(),
                        'type' => 'access_code',
                        'actor' => $c->driver?->name,
                        'entity' => $entity,
                        'detail' => 'PIN/QR emitido',
                        'reference' => 'AC-' . $c->id,
                        'driver_id' => $c->driver_id,
                    ]);
                    if ($c->used_at) {
                        $entries->push([
                            'ts' => $c->used_at->toIso8601String(),
                            'type' => 'access_code',
                            'actor' => $c->driver?->name,
                            'entity' => $entity,
                            'detail' => 'Código consumido (puerta abierta)',
                            'reference' => 'AC-' . $c->id,
                            'driver_id' => $c->driver_id,
                        ]);
                    }
                    if ($c->revoked_at) {
                        $entries->push([
                            'ts' => $c->revoked_at->toIso8601String(),
                            'type' => 'access_code',
                            'actor' => $c->driver?->name,
                            'entity' => $entity,
                            'detail' => 'Código revocado',
                            'reference' => 'AC-' . $c->id,
                            'driver_id' => $c->driver_id,
                        ]);
                    }
                });
        }

        if (! $type || $type === 'inspection') {
            VehicleInspection::with(['driver:id,name', 'vehicle:id,label,plate'])
                ->when($driverId, fn ($q) => $q->where('driver_id', $driverId))
                ->latest('submitted_at')->limit(100)->get()
                ->each(fn ($i) => $entries->push([
                    'ts' => $i->submitted_at?->toIso8601String(),
                    'type' => $i->has_critical_defect ? 'inspection_critical' : 'inspection',
                    'actor' => $i->driver?->name,
                    'entity' => $i->vehicle?->plate ?? 'vehículo',
                    'detail' => 'Inspección pre-viaje' . ($i->has_critical_defect ? ' · FALLA CRÍTICA' : ' · OK'),
                    'reference' => 'VI-' . $i->id,
                    'driver_id' => $i->driver_id,
                ]));
        }

        if (! $type || $type === 'post_trip') {
            PostTripReport::with(['driver:id,name', 'vehicle:id,plate'])
                ->when($driverId, fn ($q) => $q->where('driver_id', $driverId))
                ->latest('submitted_at')->limit(100)->get()
                ->each(fn ($r) => $entries->push([
                    'ts' => $r->submitted_at?->toIso8601String(),
                    'type' => 'post_trip',
                    'actor' => $r->driver?->name,
                    'entity' => $r->vehicle?->plate ?? 'vehículo',
                    'detail' => "Reporte post-viaje · {$r->odometer_end} km · combustible {$r->fuel_battery_level}%"
                        . ($r->new_damage ? ' · daño nuevo' : '')
                        . ($r->undelivered_count ? " · {$r->undelivered_count} no entregadas" : ''),
                    'reference' => 'PT-' . $r->id,
                    'driver_id' => $r->driver_id,
                ]));
        }

        if (! $type || $type === 'route') {
            RouteAuditLog::with('route:id,code')
                ->latest()->limit(150)->get()
                ->each(fn ($l) => $entries->push([
                    'ts' => $l->created_at?->toIso8601String(),
                    'type' => 'route',
                    'actor' => null,
                    'entity' => $l->route?->code ?? "Ruta #{$l->route_id}",
                    'detail' => $l->title,
                    'reference' => 'RA-' . $l->id,
                    'driver_id' => null,
                ]));
        }

        return response()->json(
            $entries->sortByDesc('ts')->values()->take(300)
        );
    }
}
