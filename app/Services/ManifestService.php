<?php

namespace App\Services;

use App\Exceptions\ManifestException;
use App\Models\Manifest;
use App\Models\Compartment;
use App\Models\ManifestDetail;
use App\Models\ManifestHandoverScan;
use App\Models\ManifestTransferRequest;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Services\AccessCodeService;
use App\Services\DriverNotificationService;
use App\Services\ShipmentDispatchService;

/**
 * Reglas de negocio del ciclo de vida del manifiesto (espejo de
 * src/lib/manifestFlow.js del frontend). Toda transición pasa por aquí.
 */
class ManifestService
{
    private const TRANSICIONES = [
        'asignar' => [Manifest::STATUS_CREADO, Manifest::STATUS_ASIGNADO],
        'editar' => [Manifest::STATUS_CREADO, Manifest::STATUS_ASIGNADO],
        'rechazarAsignacion' => [Manifest::STATUS_ASIGNADO],
        'iniciarRuta' => [Manifest::STATUS_ASIGNADO],
        'solicitarTraspaso' => [Manifest::STATUS_EN_RUTA],
        'rechazarTraspaso' => [Manifest::STATUS_EN_SOLICITUD_TRASPASO],
        'aprobarTraspaso' => [Manifest::STATUS_EN_SOLICITUD_TRASPASO],
        'finalizar' => [Manifest::STATUS_ASIGNADO, Manifest::STATUS_EN_RUTA],
    ];

    private function assertTransition(Manifest $manifest, string $evento): void
    {
        $desde = self::TRANSICIONES[$evento] ?? [];
        if (! in_array($manifest->status, $desde, true)) {
            throw new ManifestException(
                'TRANSICION_INVALIDA',
                "No se puede '{$evento}' un manifiesto en estado {$manifest->status}"
            );
        }
    }

    private function assertEnRuta(Manifest $manifest): void
    {
        if ($manifest->status !== Manifest::STATUS_EN_RUTA) {
            throw new ManifestException('MANIFIESTO_NO_EN_RUTA', 'El manifiesto no está en ruta');
        }
    }

    /* ---------------------------------------------------------------- */
    /* Creación y asignación                                             */
    /* ---------------------------------------------------------------- */

    /**
     * Un manifiesto es "local" o "masivo" (un solo lote de carga masiva).
     * Devuelve el lote de las guías o null si son locales; rechaza mezclas.
     */
    private function bulkImportFor(array $stops): ?int
    {
        $trackings = array_map(fn ($s) => trim($s['tracking_code']), array_values($stops));
        $ids = array_filter(array_map(fn ($s) => $s['shipment_id'] ?? null, array_values($stops)));

        $batches = Shipment::where(fn ($q) => $q->whereIn('tracking_number', $trackings)->orWhereIn('id', $ids))
            ->pluck('bulk_import_id')
            ->map(fn ($v) => $v === null ? 'local' : (int) $v)
            ->unique()
            ->values();

        if ($batches->count() > 1) {
            abort(422, json_encode([
                'message' => 'No se pueden mezclar envíos locales con envíos de una carga masiva (ni dos cargas distintas) en el mismo manifiesto.',
                'lotes' => $batches->all(),
            ]));
        }

        $only = $batches->first();

        return is_int($only) ? $only : null;
    }

    /**
     * stops: [{tracking_code, shipment_id?}] en orden de visita.
     */
    public function create(array $stops, ?User $creator, ?int $originId = null, ?string $code = null, ?string $routeType = null): Manifest
    {
        return DB::transaction(function () use ($stops, $creator, $originId, $code, $routeType) {
            // No permitir la misma guía en dos manifiestos abiertos a la vez.
            $closed = [Manifest::STATUS_COMPLETADO, Manifest::STATUS_COMPLETADO_CON_INCIDENCIAS, Manifest::STATUS_TRANSFERIDO];
            $trackings = array_map(fn ($s) => trim($s['tracking_code']), array_values($stops));
            $busy = ManifestDetail::whereIn('tracking_code', $trackings)
                ->whereHas('manifest', function ($q) use ($closed, $originId) {
                    $q->whereNotIn('status', $closed);
                    if ($originId) {
                        $q->where('id', '!=', $originId);
                    }
                })
                ->pluck('tracking_code')
                ->all();

            if ($busy) {
                abort(422, json_encode([
                    'message' => 'Una o más guías ya están asignadas a un manifiesto abierto.',
                    'duplicadas' => array_values($busy),
                ]));
            }

            if (! $code) {
                $prefix = 'MAN-'.now()->format('ymd').'-';
                $last = Manifest::where('code', 'like', $prefix.'%')
                    ->pluck('code')
                    ->map(fn ($c) => ctype_digit(substr($c, -4)) ? (int) substr($c, -4) : 0)
                    ->max() ?? 0;
                $code = $prefix.str_pad($last + 1, 4, '0', STR_PAD_LEFT);
            }

            $done = Shipment::whereIn('tracking_number', $trackings)
                ->whereIn('status', ['delivered', 'entregado', 'entregada', 'cancelled', 'cancelado', 'returned', 'devuelto'])
                ->pluck('tracking_number')
                ->all();

            if ($done) {
                abort(422, json_encode([
                    'message' => 'Una o más guías ya fueron entregadas o canceladas y no pueden re-manifestarse.',
                    'finalizadas' => array_values($done),
                ]));
            }

            $rejectedPay = Shipment::whereIn('tracking_number', $trackings)
                ->where('payment_status', 'rejected')
                ->pluck('tracking_number')
                ->all();

            if ($rejectedPay) {
                abort(422, json_encode([
                    'message' => 'Una o más guías tienen el pago rechazado y no pueden manifestarse.',
                    'rechazadas' => array_values($rejectedPay),
                ]));
            }

            $manifest = Manifest::create([
                'code' => $code,
                'status' => Manifest::STATUS_CREADO,
                'created_by' => $creator?->id,
                'origin_manifest_id' => $originId,
                'bulk_import_id' => $this->bulkImportFor($stops),
                'route_type' => in_array($routeType, Manifest::ROUTES, true) ? $routeType : Manifest::ROUTE_HUB,
            ]);

            foreach (array_values($stops) as $i => $stop) {
                $tracking = $stop['tracking_code'];
                $manifest->details()->create([
                    'sequence' => $i + 1,
                    'tracking_code' => $tracking,
                    'shipment_id' => $stop['shipment_id']
                        ?? Shipment::where('tracking_number', $tracking)->value('id'),
                    'origin_detail_id' => $stop['origin_detail_id'] ?? null,
                ]);
            }

            return $manifest->fresh('details');
        });
    }

    /** Reemplaza las paradas del manifiesto mientras no esté en ruta. */
    public function updateStops(Manifest $manifest, array $stops): Manifest
    {
        $this->assertTransition($manifest, 'editar');

        return DB::transaction(function () use ($manifest, $stops) {
            $closed = [Manifest::STATUS_COMPLETADO, Manifest::STATUS_COMPLETADO_CON_INCIDENCIAS, Manifest::STATUS_TRANSFERIDO];
            $trackings = array_map(fn ($s) => trim($s['tracking_code']), array_values($stops));
            $busy = ManifestDetail::whereIn('tracking_code', $trackings)
                ->whereHas('manifest', fn ($q) => $q->whereNotIn('status', $closed)->where('id', '!=', $manifest->id))
                ->pluck('tracking_code')
                ->all();

            if ($busy) {
                abort(422, json_encode([
                    'message' => 'Una o más guías ya están asignadas a otro manifiesto abierto.',
                    'duplicadas' => array_values($busy),
                ]));
            }

            $done = Shipment::whereIn('tracking_number', $trackings)
                ->whereIn('status', ['delivered', 'entregado', 'entregada', 'cancelled', 'cancelado', 'returned', 'devuelto'])
                ->pluck('tracking_number')
                ->all();

            if ($done) {
                abort(422, json_encode([
                    'message' => 'Una o más guías ya fueron entregadas o canceladas y no pueden re-manifestarse.',
                    'finalizadas' => array_values($done),
                ]));
            }

            $rejectedPay = Shipment::whereIn('tracking_number', $trackings)
                ->where('payment_status', 'rejected')
                ->pluck('tracking_number')
                ->all();

            if ($rejectedPay) {
                abort(422, json_encode([
                    'message' => 'Una o más guías tienen el pago rechazado y no pueden manifestarse.',
                    'rechazadas' => array_values($rejectedPay),
                ]));
            }

            $manifest->update(['bulk_import_id' => $this->bulkImportFor($stops)]);
            $manifest->details()->delete();
            foreach (array_values($stops) as $i => $stop) {
                $tracking = $stop['tracking_code'];
                $manifest->details()->create([
                    'sequence' => $i + 1,
                    'tracking_code' => $tracking,
                    'shipment_id' => $stop['shipment_id']
                        ?? Shipment::where('tracking_number', $tracking)->value('id'),
                    'origin_detail_id' => $stop['origin_detail_id'] ?? null,
                ]);
            }

            return $manifest->fresh('details');
        });
    }

    /** Operador asigna chofer + vehículo (CREADO → ASIGNADO). */
    /** @return array{manifest: Manifest, issued_codes: array} */
    public function assign(Manifest $manifest, int $driverId, ?int $vehicleId): array
    {
        $this->assertTransition($manifest, 'asignar');
        if (! $vehicleId) {
            throw new ManifestException('ASIGNACION_INCOMPLETA', 'Asignar requiere chofer y vehículo');
        }
        $reassigned = (int) $manifest->driver_id !== (int) $driverId
            || (int) $manifest->vehicle_id !== (int) $vehicleId;

        $manifest->update([
            'status' => Manifest::STATUS_ASIGNADO,
            'driver_id' => $driverId,
            'vehicle_id' => $vehicleId,
            'assignment_rejection_reason' => null,
        ]);

        $issuedCodes = $reassigned
            ? $this->reissueLockerCodes($manifest, $driverId, $vehicleId)
            : [];

        // Sincronía: asignar el manifiesto al chofer pasa los envíos a "En tránsito".
        $manifest->details()->whereNotNull('shipment_id')->get()
            ->each(function (ManifestDetail $detail) use ($driverId) {
                if (! $detail->shipment) {
                    return;
                }
                $status = (string) $detail->shipment->status;
                $next = in_array($status, ['pending', 'assigned', 'picked_up', 'in_hub'], true)
                    ? 'in_transit' : $status;
                $detail->shipment->update([
                    'driver_id' => $driverId,
                    'assigned_at' => now(),
                    'status' => $next,
                ]);
            });

        app(DriverNotificationService::class)->send(
            $driverId,
            'Nuevo manifiesto asignado',
            "Se te asignó el manifiesto {$manifest->code} con {$manifest->details()->count()} paradas."
        );

        return ['manifest' => $manifest->fresh(), 'issued_codes' => $issuedCodes];
    }

    /**
     * Sustitución de chofer/vehículo: actualiza los compartimentos vinculados
     * al manifiesto al nuevo vehículo y emite un PIN/QR nuevo para el chofer
     * entrante (el anterior queda revocado por ManifestObserver + issue()).
     */
    /** @return array<int, array{compartment_id: int, pin: string, qr_payload: string, expires_at: ?string}> */
    private function reissueLockerCodes(Manifest $manifest, int $driverId, int $vehicleId): array
    {
        $driver = User::find($driverId);
        if (! $driver) {
            return [];
        }

        return Compartment::where('manifest_id', $manifest->id)->get()
            ->map(function (Compartment $compartment) use ($driver, $vehicleId) {
                $compartment->update(['vehicle_id' => $vehicleId]);
                $issued = app(AccessCodeService::class)->issue($compartment, $driver);

                return [
                    'compartment_id' => $compartment->id,
                    'compartment_label' => $compartment->label,
                    'pin' => $issued['pin'],
                    'qr_payload' => $issued['qr_payload'],
                    'expires_at' => $issued['code']->expires_at?->toIso8601String(),
                ];
            })
            ->all();
    }

    /** El chofer rechaza la oferta: vuelve a CREADO sin chofer/vehículo. */
    public function rejectAssignment(Manifest $manifest, ?string $reason): Manifest
    {
        $this->assertTransition($manifest, 'rechazarAsignacion');
        $manifest->update([
            'status' => Manifest::STATUS_CREADO,
            'driver_id' => null,
            'vehicle_id' => null,
            'assignment_rejection_reason' => $reason,
        ]);

        // Sincronía: los envíos vuelven al pool de operaciones (por dispatch
        // para limpiar también cualquier parada de ruta que tuvieran).
        $manifest->details()->whereNotNull('shipment_id')->get()
            ->each(function (ManifestDetail $detail) {
                if ($detail->shipment) {
                    app(ShipmentDispatchService::class)
                        ->assignDriver($detail->shipment, null, internal: true);
                }
            });

        return $manifest->fresh();
    }

    public function startRoute(Manifest $manifest): Manifest
    {
        $this->assertTransition($manifest, 'iniciarRuta');
        $missing = app(DepartureGateService::class)
            ->missing($manifest->driver, $manifest->vehicle, $manifest);
        if ($missing !== []) {
            abort(
                in_array(DepartureGateService::MISSING_SAFETY_HOLD, $missing, true) ? 423 : 422,
                json_encode([
                    'message' => in_array(DepartureGateService::MISSING_SAFETY_HOLD, $missing, true)
                        ? 'El vehículo asignado está en Safety Hold: '
                            . ($manifest->vehicle->safety_hold_reason ?? 'defecto crítico pendiente de resolución.')
                        : 'Faltan prerequisitos para iniciar la ruta.',
                    'missing' => $missing,
                ])
            );
        }
        $manifest->update([
            'status' => Manifest::STATUS_EN_RUTA,
            'started_at' => now(),
        ]);

        // Sincronía: al iniciar la ruta el chofer ya cargó el paquete en el vehículo → "En ruta de entrega".
        $manifest->details()->whereNotNull('shipment_id')->with('shipment')->get()
            ->each(function (ManifestDetail $detail) {
                if ($detail->shipment && in_array((string) $detail->shipment->status, ['pending', 'assigned', 'picked_up', 'in_hub', 'in_transit', 'transit'], true)) {
                    $detail->shipment->update(['status' => 'out_for_delivery']);
                }
            });

        return $manifest->fresh();
    }

    /* ---------------------------------------------------------------- */
    /* POD                                                               */
    /* ---------------------------------------------------------------- */

    /** Próxima parada pendiente (menor sequence sin resolver). */
    public function nextStop(Manifest $manifest): ?ManifestDetail
    {
        return $manifest->details()
            ->where('status', ManifestDetail::STATUS_PENDIENTE)
            ->orderBy('sequence')
            ->first();
    }

    /**
     * Valida un código escaneado (QR) o digitado (fallback manual).
     * strict=true exige que corresponda a la parada actual.
     */
    public function validateScan(Manifest $manifest, string $code, bool $strict = true): ManifestDetail
    {
        $this->assertEnRuta($manifest);

        $detail = $manifest->details()
            ->where('tracking_code', trim($code))
            ->first();

        if (! $detail) {
            throw new ManifestException('QR_NO_PERTENECE', 'El paquete no pertenece al manifiesto activo');
        }
        if ($detail->status !== ManifestDetail::STATUS_PENDIENTE) {
            throw new ManifestException('YA_REGISTRADO', "El paquete ya figura como {$detail->status}");
        }
        $next = $this->nextStop($manifest);
        if ($strict && $next && $detail->id !== $next->id) {
            throw new ManifestException('PARADA_INCORRECTA', 'El paquete no coincide con la parada actual');
        }

        return $detail;
    }

    /**
     * Entrega exitosa. Requiere evidencia; guarda GPS/hora/vía de captura.
     * meta: evidence_url?, evidence_path?, lat, lng, gps_accuracy, visited_at, via
     */
    public function deliver(Manifest $manifest, ManifestDetail $detail, array $meta): Manifest
    {
        $this->assertEnRuta($manifest);
        if ($detail->manifest_id !== $manifest->id) {
            throw new ManifestException('DETALLE_NO_EXISTE', 'Detalle no encontrado');
        }
        if ($detail->status !== ManifestDetail::STATUS_PENDIENTE) {
            throw new ManifestException('YA_REGISTRADO', 'La parada ya fue resuelta');
        }
        $evidenceUrl = $meta['evidence_url'] ?? $meta['evidence_path'] ?? null;
        if (! $evidenceUrl) {
            throw new ManifestException('SIN_EVIDENCIA', 'El POD requiere fotografía de evidencia');
        }

        $detail->update([
            'status' => ManifestDetail::STATUS_ENTREGADO,
            'evidence_url' => $meta['evidence_url'] ?? null,
            'evidence_path' => $meta['evidence_path'] ?? null,
            'capture_via' => $meta['via'] ?? ManifestDetail::VIA_QR,
            'lat' => $meta['lat'] ?? null,
            'lng' => $meta['lng'] ?? null,
            'gps_accuracy' => $meta['gps_accuracy'] ?? null,
            'visited_at' => $meta['visited_at'] ?? now(),
        ]);
        // Sincronía: el estado del envío pasa por el dispatch service para
        // que la parada de ruta y el progreso también se actualicen.
        if ($detail->shipment) {
            app(ShipmentDispatchService::class)
                ->applyStatus($detail->shipment, 'delivered');
        }

        // La entrega es por envío: al resolverse la última parada pendiente
        // el manifiesto se cierra solo, cada cliente queda con su POD.
        $this->autoCloseIfResolved($manifest->fresh());

        return $manifest->fresh('details');
    }

    /** Escanea/digita código → valida → registra entrega. */
    public function deliverByCode(Manifest $manifest, string $code, array $meta): Manifest
    {
        $detail = $this->validateScan($manifest, $code, ($meta['strict'] ?? true) === true);

        return $this->deliver($manifest, $detail, $meta);
    }

    /** Entrega fallida: causa obligatoria (NO_ENTREGADO). */
    public function fail(Manifest $manifest, ManifestDetail $detail, string $reason, array $meta = []): Manifest
    {
        $this->assertEnRuta($manifest);
        if (! $reason) {
            throw new ManifestException('SIN_MOTIVO', 'Registrar incidencia requiere la causa');
        }
        if ($detail->manifest_id !== $manifest->id) {
            throw new ManifestException('DETALLE_NO_EXISTE', 'Detalle no encontrado');
        }
        if ($detail->status !== ManifestDetail::STATUS_PENDIENTE) {
            throw new ManifestException('YA_REGISTRADO', 'La parada ya fue resuelta');
        }

        $detail->update([
            'status' => ManifestDetail::STATUS_NO_ENTREGADO,
            'failure_reason' => $reason,
            'lat' => $meta['lat'] ?? null,
            'lng' => $meta['lng'] ?? null,
            'visited_at' => now(),
        ]);
        if ($detail->shipment) {
            app(ShipmentDispatchService::class)
                ->applyStatus($detail->shipment, 'incident', $reason);
        }

        $this->autoCloseIfResolved($manifest->fresh());

        return $manifest->fresh('details');
    }

    /* ---------------------------------------------------------------- */
    /* Cierre                                                            */
    /* ---------------------------------------------------------------- */

    public function finalize(Manifest $manifest): Manifest
    {
        $this->assertTransition($manifest, 'finalizar');
        if ($manifest->roadside_assistance_pending) {
            throw new ManifestException('ASISTENCIA_PENDIENTE', 'Hay una asistencia vial pendiente de resolver');
        }
        return DB::transaction(function () use ($manifest) {
            // Las paradas sin resolver regresan a operaciones: quedan como
            // NO_ENTREGADO en este manifiesto y su envío se desasigna del
            // chofer para que pueda re-manifestarse.
            $pendingDetails = $manifest->details()
                ->where('status', ManifestDetail::STATUS_PENDIENTE)
                ->get();

            foreach ($pendingDetails as $detail) {
                $detail->update([
                    'status' => ManifestDetail::STATUS_NO_ENTREGADO,
                    'failure_reason' => 'Devuelta a operaciones al finalizar la ruta.',
                ]);

                // Sincronía: desasignar por dispatch elimina la parada
                // fantasma de la ruta del chofer y refresca su progreso.
                if ($detail->shipment_id && ($shipment = $detail->shipment)) {
                    app(ShipmentDispatchService::class)
                        ->assignDriver($shipment, null, internal: true);
                }
            }

            $conIncidencias = $manifest->details()
                ->whereIn('status', [
                    ManifestDetail::STATUS_NO_ENTREGADO,
                ])
                ->exists();

            $manifest->update([
                'status' => $conIncidencias
                    ? Manifest::STATUS_COMPLETADO_CON_INCIDENCIAS
                    : Manifest::STATUS_COMPLETADO,
                'closed_at' => now(),
            ]);

            return $manifest->fresh();
        });
    }

    /**
     * Cierre automático: las entregas/fallos son por envío. Cuando no queda
     * ninguna parada pendiente, el manifiesto se finaliza solo — no hace
     * falta un cierre manual. Solo aplica a manifiestos en curso/asignados;
     * en solicitud de traspaso manda el flujo de traspaso.
     */
    public function autoCloseIfResolved(Manifest $manifest): void
    {
        if (! in_array($manifest->status, [
            Manifest::STATUS_CREADO,
            Manifest::STATUS_ASIGNADO,
            Manifest::STATUS_EN_RUTA,
        ], true)) {
            return;
        }

        $pendiente = $manifest->details()
            ->where('status', ManifestDetail::STATUS_PENDIENTE)
            ->exists();
        if ($pendiente) {
            return;
        }

        $conIncidencias = $manifest->details()
            ->where('status', ManifestDetail::STATUS_NO_ENTREGADO)
            ->exists();

        $manifest->update([
            'status' => $conIncidencias
                ? Manifest::STATUS_COMPLETADO_CON_INCIDENCIAS
                : Manifest::STATUS_COMPLETADO,
            'closed_at' => now(),
        ]);

        if ($manifest->driver_id) {
            app(DriverNotificationService::class)->send(
                $manifest->driver_id,
                'Manifiesto completado',
                "El manifiesto {$manifest->code} se cerró: todas las paradas están resueltas."
            );
        }
    }

    /* ---------------------------------------------------------------- */
    /* Traspaso                                                          */
    /* ---------------------------------------------------------------- */

    /**
     * Chofer solicita traspaso. detailIds vacío = todos los pendientes;
     * subconjunto = traspaso parcial.
     */
    public function requestTransfer(Manifest $manifest, string $reason, ?array $detailIds, User $requester): ManifestTransferRequest
    {
        $this->assertTransition($manifest, 'solicitarTraspaso');
        if (! $reason) {
            throw new ManifestException('SIN_MOTIVO', 'La solicitud requiere el motivo de la incidencia');
        }

        $pendingIds = $manifest->details()
            ->where('status', ManifestDetail::STATUS_PENDIENTE)
            ->pluck('id');
        $ids = $detailIds ? array_values($detailIds) : $pendingIds->all();

        if (! count($ids)) {
            throw new ManifestException('SIN_ITEMS', 'No hay paradas pendientes para trasladar');
        }
        if (count(array_diff($ids, $pendingIds->all()))) {
            throw new ManifestException('ITEMS_INVALIDOS', 'Solo pueden trasladarse paradas pendientes');
        }

        return DB::transaction(function () use ($manifest, $reason, $ids, $requester) {
            $solicitud = $manifest->transferRequests()->create([
                'reason' => $reason,
                'status' => ManifestTransferRequest::STATUS_PENDIENTE,
                'requested_by' => $requester->id,
                'detail_ids' => $ids,
            ]);
            $manifest->update(['status' => Manifest::STATUS_EN_SOLICITUD_TRASPASO]);

            return $solicitud;
        });
    }

    /**
     * Operaciones aprueba: congela entregados, los seleccionados pasan a
     * TRANSFERIDO, los pendientes no seleccionados quedan NO_ENTREGADO,
     * el original queda TRANSFERIDO y se genera el derivado ASIGNADO
     * al chofer de reemplazo.
     *
     * @return array{original: Manifest, derivado: Manifest}
     */
    public function approveTransfer(
        Manifest $manifest,
        ManifestTransferRequest $request,
        User $reviewer,
        int $replacementDriverId,
        ?int $replacementVehicleId = null,
        string $pendingReason = 'NO_TRANSFERIDO'
    ): array {
        $this->assertTransition($manifest, 'aprobarTraspaso');
        $this->assertPendingRequest($manifest, $request);

        return DB::transaction(function () use ($manifest, $request, $reviewer, $replacementDriverId, $replacementVehicleId, $pendingReason) {
            $selected = collect($request->detail_ids);

            foreach ($manifest->details as $detail) {
                if ($detail->status !== ManifestDetail::STATUS_PENDIENTE) {
                    continue; // entregados congelados, fallos conservados
                }
                $detail->update($selected->contains($detail->id)
                    ? ['status' => ManifestDetail::STATUS_TRANSFERIDO]
                    : ['status' => ManifestDetail::STATUS_NO_ENTREGADO,
                       'failure_reason' => $pendingReason,
                       'visited_at' => now()]);
            }

            $request->update([
                'status' => ManifestTransferRequest::STATUS_APROBADA,
                'reviewed_by' => $reviewer->id,
                'resolved_at' => now(),
            ]);

            $derivados = $manifest->transferRequests()
                ->where('status', ManifestTransferRequest::STATUS_APROBADA)
                ->count();
            $derivado = $this->create(
                $manifest->details()
                    ->where('status', ManifestDetail::STATUS_TRANSFERIDO)
                    ->orderBy('sequence')
                    ->get()
                    ->map(fn (ManifestDetail $d) => [
                        'tracking_code' => $d->tracking_code,
                        'shipment_id' => $d->shipment_id,
                        'origin_detail_id' => $d->id,
                    ])->all(),
                $reviewer,
                $manifest->id,
                "{$manifest->code}-D{$derivados}",
                $manifest->route_type
            );
            $derivado->update([
                'status' => Manifest::STATUS_ASIGNADO,
                'driver_id' => $replacementDriverId,
                'vehicle_id' => $replacementVehicleId,
            ]);

            // Sincronía: los envíos transferidos pasan al chofer de reemplazo
            // para que operaciones no los vea aún con el chofer anterior.
            $derivado->details()->whereNotNull('shipment_id')->get()
                ->each(function (ManifestDetail $detail) use ($replacementDriverId) {
                    if (! $detail->shipment) {
                        return;
                    }
                    $status = (string) $detail->shipment->status;
                    $next = in_array($status, ['pending', 'assigned', 'picked_up', 'in_hub'], true)
                        ? 'in_transit' : $status;
                    $detail->shipment->update([
                        'driver_id' => $replacementDriverId,
                        'assigned_at' => now(),
                        'status' => $next,
                    ]);
                });

            app(DriverNotificationService::class)->send(
                $replacementDriverId,
                'Nuevo manifiesto asignado',
                "Se te asignó el manifiesto {$derivado->code} (traspaso de {$manifest->code})."
            );

            $manifest->update([
                'status' => Manifest::STATUS_TRANSFERIDO,
                'closed_at' => now(),
            ]);

            return ['original' => $manifest->fresh(), 'derivado' => $derivado->fresh('details')];
        });
    }

    /**
     * Rechazo: el manifiesto vuelve a EN_RUTA y queda marcado
     * roadside_assistance_pending (el chofer aguarda remolque/asistencia).
     */
    public function rejectTransfer(
        Manifest $manifest,
        ManifestTransferRequest $request,
        User $reviewer,
        ?string $reason = null
    ): Manifest {
        $this->assertTransition($manifest, 'rechazarTraspaso');
        $this->assertPendingRequest($manifest, $request);

        return DB::transaction(function () use ($manifest, $request, $reviewer, $reason) {
            $request->update([
                'status' => ManifestTransferRequest::STATUS_RECHAZADA,
                'reviewed_by' => $reviewer->id,
                'resolution_reason' => $reason,
                'resolved_at' => now(),
            ]);
            $manifest->update([
                'status' => Manifest::STATUS_EN_RUTA,
                'roadside_assistance_pending' => true,
            ]);

            return $manifest->fresh();
        });
    }

    /** La asistencia llegó: libera el bloqueo y permite seguir o re-solicitar. */
    public function resolveAssistance(Manifest $manifest): Manifest
    {
        $this->assertEnRuta($manifest);
        $manifest->update(['roadside_assistance_pending' => false]);

        return $manifest->fresh();
    }

    private function assertPendingRequest(Manifest $manifest, ManifestTransferRequest $request): void
    {
        if ($request->manifest_id !== $manifest->id) {
            throw new ManifestException('SOLICITUD_NO_EXISTE', 'Solicitud de traspaso no encontrada');
        }
        if ($request->status !== ManifestTransferRequest::STATUS_PENDIENTE) {
            throw new ManifestException('SOLICITUD_RESUELTA', 'La solicitud ya fue resuelta');
        }
    }

    /* ---------------------------------------------------------------- */
    /* Handover físico — doble escaneo en el punto de avería             */
    /* ---------------------------------------------------------------- */

    /**
     * Registra scan-out (chofer origen) o scan-in (reemplazo) de un bulto
     * del manifiesto derivado.
     */
    public function handoverScan(Manifest $derived, string $code, string $phase, ?User $scanner, ?float $lat = null, ?float $lng = null): array
    {
        if ($derived->handover_closed_at) {
            throw new ManifestException('HANDOVER_CERRADO', 'El traspaso físico ya fue cerrado');
        }
        if (! in_array($phase, [ManifestHandoverScan::PHASE_OUT, ManifestHandoverScan::PHASE_IN], true)) {
            throw new ManifestException('FASE_INVALIDA', 'La fase debe ser out o in');
        }

        $derived->handoverScans()->create([
            'tracking_code' => trim($code),
            'phase' => $phase,
            'scanned_by' => $scanner?->id,
            'lat' => $lat,
            'lng' => $lng,
            'scanned_at' => now(),
        ]);

        return $this->handoverStatus($derived->fresh('handoverScans', 'details'));
    }

    /**
     * Resumen de custodia: esperados, entregados (out+in), pendientes y
     * discrepancias (SIN_SCAN_OUT, PAQUETE_NO_ESPERADO).
     */
    public function handoverStatus(Manifest $derived): array
    {
        $expected = $derived->details->pluck('tracking_code');
        $scans = $derived->handoverScans;

        $outs = $scans->where('phase', ManifestHandoverScan::PHASE_OUT)->groupBy('tracking_code');
        $ins = $scans->where('phase', ManifestHandoverScan::PHASE_IN)->groupBy('tracking_code');

        $discrepancias = [];
        foreach ($ins as $code => $_) {
            if ($expected->contains($code) && ! $outs->has($code)) {
                $discrepancias[] = ['codigo' => $code, 'motivo' => 'SIN_SCAN_OUT'];
            }
        }
        foreach ($scans->pluck('tracking_code')->unique() as $code) {
            if (! $expected->contains($code)) {
                $discrepancias[] = ['codigo' => $code, 'motivo' => 'PAQUETE_NO_ESPERADO'];
            }
        }

        $pendientes = $expected->filter(fn ($c) => ! $ins->has($c))->values();
        $entregados = $expected->filter(fn ($c) => $outs->has($c) && $ins->has($c))->values();
        $discrepancias = collect($discrepancias)->unique('codigo')->values();

        return [
            'esperados' => $expected->count(),
            'entregados' => $entregados->count(),
            'pendientes' => $pendientes->all(),
            'discrepancias' => $discrepancias->all(),
            'completo' => $expected->count() > 0 && $pendientes->isEmpty() && $discrepancias->isEmpty(),
            'cerrado' => (bool) $derived->handover_closed_at,
        ];
    }

    /* ---------------------------------------------------------------- */
    /* Verificación de carga — escaneo de paquetes antes de salir         */
    /* ---------------------------------------------------------------- */

    /**
     * Registra el escaneo de un bulto del manifiesto en la verificación de
     * carga previa a la salida. Reusa manifest_handover_scans con phase
     * 'load' (auditable, con GPS y timestamp).
     */
    public function loadScan(Manifest $manifest, string $code, User $scanner, ?float $lat = null, ?float $lng = null): array
    {
        $manifest->handoverScans()->create([
            'tracking_code' => trim($code),
            'phase' => ManifestHandoverScan::PHASE_LOAD,
            'scanned_by' => $scanner->id,
            'lat' => $lat,
            'lng' => $lng,
            'scanned_at' => now(),
        ]);

        return $this->loadStatus($manifest->fresh('handoverScans', 'details'));
    }

    /** Resumen de la verificación de carga del manifiesto. */
    public function loadStatus(Manifest $manifest): array
    {
        $expected = $manifest->details->pluck('tracking_code');
        $scanned = $manifest->handoverScans
            ->where('phase', ManifestHandoverScan::PHASE_LOAD)
            ->groupBy('tracking_code');

        $verificados = $expected->filter(fn ($c) => $scanned->has($c))->values();
        $pendientes = $expected->filter(fn ($c) => ! $scanned->has($c))->values();
        $noEsperados = $scanned->keys()
            ->filter(fn ($c) => ! $expected->contains($c))
            ->values();

        return [
            'esperados' => $expected->count(),
            'verificados' => $verificados->count(),
            'pendientes' => $pendientes->all(),
            'no_esperados' => $noEsperados->all(),
            'completo' => $expected->count() > 0
                && $pendientes->isEmpty()
                && $noEsperados->isEmpty(),
        ];
    }

    /** Cierra el handover; con discrepancias queda marcado en el manifiesto. */
    public function closeHandover(Manifest $derived): array
    {
        $status = $this->handoverStatus($derived->fresh('handoverScans', 'details'));
        $derived->update([
            'handover_closed_at' => now(),
            'handover_discrepancies' => ! $status['completo'],
        ]);
        $status['cerrado'] = true;

        return $status;
    }
}
