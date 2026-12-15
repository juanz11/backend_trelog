<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Manifest extends Model
{
    public const STATUS_CREADO = 'CREADO';
    public const STATUS_ASIGNADO = 'ASIGNADO';
    public const STATUS_EN_RUTA = 'EN_RUTA';
    public const STATUS_EN_SOLICITUD_TRASPASO = 'EN_SOLICITUD_TRASPASO';
    public const STATUS_COMPLETADO = 'COMPLETADO';
    public const STATUS_COMPLETADO_CON_INCIDENCIAS = 'COMPLETADO_CON_INCIDENCIAS';
    public const STATUS_TRANSFERIDO = 'TRANSFERIDO';

    public const ROUTE_HUB = 'hub';
    public const ROUTE_DIRECT = 'directo';
    public const ROUTES = [self::ROUTE_HUB, self::ROUTE_DIRECT];

    public const STATUSES = [
        self::STATUS_CREADO,
        self::STATUS_ASIGNADO,
        self::STATUS_EN_RUTA,
        self::STATUS_EN_SOLICITUD_TRASPASO,
        self::STATUS_COMPLETADO,
        self::STATUS_COMPLETADO_CON_INCIDENCIAS,
        self::STATUS_TRANSFERIDO,
    ];

    protected $fillable = [
        'code', 'status', 'driver_id', 'vehicle_id', 'origin_manifest_id', 'bulk_import_id', 'route_type',
        'created_by', 'assignment_rejection_reason', 'roadside_assistance_pending',
        'started_at', 'closed_at', 'handover_closed_at', 'handover_discrepancies',
        'hub_received_at', 'hub_dispatched_at',
    ];

    protected function casts(): array
    {
        return [
            'roadside_assistance_pending' => 'boolean',
            'handover_discrepancies' => 'boolean',
            'started_at' => 'datetime',
            'closed_at' => 'datetime',
            'handover_closed_at' => 'datetime',
            'hub_received_at' => 'datetime',
            'hub_dispatched_at' => 'datetime',
        ];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function origin(): BelongsTo
    {
        return $this->belongsTo(Manifest::class, 'origin_manifest_id');
    }

    public function bulkImport(): BelongsTo
    {
        return $this->belongsTo(BulkImport::class);
    }

    public function derivedManifests(): HasMany
    {
        return $this->hasMany(Manifest::class, 'origin_manifest_id');
    }

    public function details(): HasMany
    {
        return $this->hasMany(ManifestDetail::class)->orderBy('sequence');
    }

    public function transferRequests(): HasMany
    {
        return $this->hasMany(ManifestTransferRequest::class)->latest();
    }

    public function handoverScans(): HasMany
    {
        return $this->hasMany(ManifestHandoverScan::class)->orderBy('scanned_at');
    }

    public function hubScans(): HasMany
    {
        return $this->hasMany(ManifestHubScan::class)->orderBy('scanned_at');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(ManifestAdjustment::class)->latest();
    }

    public function compartments(): HasMany
    {
        return $this->hasMany(Compartment::class);
    }

    public function progress(): float
    {
        $total = $this->details->count();
        if ($total === 0) {
            return 0.0;
        }
        $resolved = $this->details->whereIn('status', [
            ManifestDetail::STATUS_ENTREGADO,
            ManifestDetail::STATUS_NO_ENTREGADO,
        ])->count();

        return $resolved / $total;
    }

    /** Serialización alineada con el contrato del frontend/mock API. */
    public function toApi(): array
    {
        $this->loadMissing(['details.shipment', 'transferRequests', 'driver.driverProfile', 'vehicle', 'bulkImport.company:id,name', 'bulkImport.user:id,name,email']);

        return [
            'id' => $this->id,
            'codigo' => $this->code,
            'estado' => $this->status,
            'choferId' => $this->driver_id,
            'chofer' => $this->driver ? [
                'id' => $this->driver->id,
                'nombre' => $this->driver->name,
                'telefono' => $this->driver->phone,
                'email' => $this->driver->email,
                'documento' => $this->driver->driverProfile?->driver_id,
            ] : null,
            'vehiculo' => $this->vehicle ? [
                'id' => $this->vehicle->id,
                'nombre' => $this->vehicle->name ?? trim(($this->vehicle->brand ?? '') . ' ' . ($this->vehicle->model ?? '')),
                'placa' => $this->vehicle->plate ?? null,
            ] : null,
            'vehiculoId' => $this->vehicle_id,
            'idManifiestoOrigen' => $this->origin_manifest_id,
            'tipo' => $this->bulk_import_id ? 'masivo' : 'local',
            'ruta' => $this->route_type ?: self::ROUTE_HUB,
            'cargaMasiva' => $this->bulkImport ? [
                'id' => $this->bulkImport->id,
                'archivo' => $this->bulkImport->filename,
                'cliente' => $this->bulkImport->company?->name ?? $this->bulkImport->user?->name,
                'fecha' => $this->bulkImport->created_at?->toISOString(),
            ] : null,
            'creadoPor' => $this->created_by,
            'fechaCreacion' => $this->created_at?->toISOString(),
            'fechaInicioRuta' => $this->started_at?->toISOString(),
            'fechaCierre' => $this->closed_at?->toISOString(),
            'asistenciaVialPendiente' => $this->roadside_assistance_pending,
            'hubRecibidoAt' => $this->hub_received_at?->toISOString(),
            'hubDespachadoAt' => $this->hub_dispatched_at?->toISOString(),
            'progreso' => $this->progress(),
            'detalles' => $this->details->map(fn (ManifestDetail $d) => [
                'id' => $d->id,
                'secuenciaVisita' => $d->sequence,
                'pedidoId' => $d->shipment_id,
                'codigoSeguimiento' => $d->tracking_code,
                'detalleOrigenId' => $d->origin_detail_id,
                'estado' => $d->status,
                'ubicacion' => $d->location,
                'horaVisita' => $d->visited_at?->toISOString(),
                'motivoFallo' => $d->failure_reason,
                'evidenciaUrl' => $d->evidence_url ?: ($d->evidence_path ? Storage::url($d->evidence_path) : null),
                'capturaVia' => $d->capture_via,
                'lat' => $d->lat,
                'lng' => $d->lng,
                'gpsPrecision' => $d->gps_accuracy,
                'pedido' => $d->shipment ? [
                    'id' => $d->shipment->id,
                    'destinatario' => $d->shipment->recipient_name,
                    'destino' => $d->shipment->destination,
                    'origen' => $d->shipment->origin,
                    'direccion' => $d->shipment->recipient_address,
                    'telefono' => $d->shipment->recipient_phone,
                    'email' => $d->shipment->recipient_email,
                    'notas' => $d->shipment->notes,
                    'cargaMasivaId' => $d->shipment->bulk_import_id,
                    'peso' => $d->shipment->weight ?: collect($d->shipment->packages ?: [])->sum('weight') ?: null,
                    'piezas' => $d->shipment->pieces ?: collect($d->shipment->packages ?: [])->sum('pieces') ?: null,
                    'monto' => $d->shipment->amount,
                    'estado' => $d->shipment->status,
                    'tipoServicio' => $d->shipment->service_type,
                    'modoEntrega' => $d->shipment->delivery_mode,
                    'fechaRecogida' => $d->shipment->pickup_date?->toDateString(),
                    'ventanaRecogida' => $d->shipment->pickup_window,
                    'paquetes' => $d->shipment->packages,
                ] : null,
            ])->values(),
            'solicitudes' => $this->transferRequests->map(fn (ManifestTransferRequest $s) => [
                'id' => $s->id,
                'fechaSolicitud' => $s->created_at?->toISOString(),
                'motivoIncidencia' => $s->reason,
                'estado' => $s->status,
                'solicitadoPor' => $s->requested_by,
                'revisadoPor' => $s->reviewed_by,
                'fechaResolucion' => $s->resolved_at?->toISOString(),
                'motivoResolucion' => $s->resolution_reason,
                'items' => $s->detail_ids,
            ])->values(),
            'derivados' => $this->derivedManifests->map(fn (Manifest $d) => [
                'id' => $d->id,
                'codigo' => $d->code,
                'estado' => $d->status,
            ])->values(),
        ];
    }
}
