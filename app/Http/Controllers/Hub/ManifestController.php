<?php

namespace App\Http\Controllers\Hub;

use App\Exceptions\ManifestException;
use App\Http\Controllers\Controller;
use App\Models\Manifest;
use App\Models\ManifestAdjustment;
use App\Models\ManifestHubScan;
use App\Models\Shipment;
use App\Services\HubManifestService;
use App\Services\ShipmentDispatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * DCU-08 Hub y almacén — operario escanea contra manifiesto, supervisor
 * aprueba ajustes. Permisos: hub.view (lectura), hub.manage (escaneos,
 * recepción, despacho, registro de ajustes), hub.adjustments.approve.
 */
class ManifestController extends Controller
{
    public function __construct(private readonly HubManifestService $service) {}

    public function index(): JsonResponse
    {
        $manifests = Manifest::with(['details', 'transferRequests'])
            ->where('route_type', '<>', Manifest::ROUTE_DIRECT)
            ->orderByDesc('created_at')
            ->get();

        return response()->json($manifests->map(fn (Manifest $m) => $m->toApi()));
    }

    /** Detalle del manifiesto + conciliación de hub. */
    public function show(Manifest $manifest): JsonResponse
    {
        return response()->json([
            'manifest' => $manifest->toApi(),
            'conciliacion' => $this->service->reconciliation($manifest),
            'escaneos' => $manifest->hubScans->map(fn ($s) => [
                'id' => $s->id,
                'tracking_code' => $s->tracking_code,
                'fase' => $s->phase,
                'ubicacion' => $s->location,
                'condicion' => $s->condition,
                'scanned_by' => $s->scanned_by,
                'scanned_at' => $s->scanned_at?->toISOString(),
                'notas' => $s->notes,
            ])->values(),
        ]);
    }

    /** Escaneo de entrada (in) o salida (out) de paquete contra manifiesto. */
    public function scan(Request $request, Manifest $manifest): JsonResponse
    {
        $data = $request->validate([
            'codigo' => ['required', 'string', 'max:100'],
            'phase' => ['required', 'in:in,out,move,inspect'],
            'location' => ['nullable', 'string', 'max:100'],
            'condition' => ['nullable', 'in:ok,damaged,opened'],
            'notes' => ['nullable', 'string', 'max:500'],
            'evidence' => ['nullable', 'image', 'max:8192'],
        ]);

        $meta = [
            'notes' => $data['notes'] ?? null,
            'location' => $data['location'] ?? null,
            'condition' => $data['condition'] ?? null,
        ];
        if ($request->hasFile('evidence')) {
            $meta['evidence_path'] = $request->file('evidence')->store('hub-evidence', 'public');
        }

        $scan = $this->service->scan($manifest, $data['codigo'], $data['phase'], $request->user(), $meta);

        return response()->json([
            'scan' => $scan,
            'conciliacion' => $this->service->reconciliation($manifest->fresh()),
        ], 201);
    }

    /** Marca la recepción del manifiesto en el hub. */
    public function receive(Manifest $manifest): JsonResponse
    {
        $manifest = $this->service->receive($manifest);

        return response()->json([
            'manifest' => $manifest->toApi(),
            'conciliacion' => $this->service->reconciliation($manifest),
        ]);
    }

    /** Despacha el manifiesto; bloqueado por diferencias sin ajuste. */
    public function dispatchManifest(Manifest $manifest): JsonResponse
    {
        $manifest = $this->service->dispatch($manifest);

        return response()->json([
            'manifest' => $manifest->toApi(),
            'conciliacion' => $this->service->reconciliation($manifest),
        ]);
    }

    /**
     * Confirmación de entrega desde el hub: escanea la etiqueta del paquete
     * (código de barras o URL del QR) y marca el envío como delivered.
     * Solo aplica a paquetes que pertenecen a este manifiesto y que aún
     * no estén cerrados.
     */
    public function deliverScan(Request $request, Manifest $manifest): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:500']]);

        if (! $manifest->hub_dispatched_at) {
            return response()->json(['message' => 'El manifiesto aún no ha sido despachado del hub.'], 422);
        }

        $code = trim($data['code']);
        if (preg_match('/[?&]code=([^&]+)/i', $code, $m)) {
            $code = urldecode($m[1]);
        }
        $code = strtoupper($code);

        $detail = $manifest->details()->where('tracking_code', $code)->first();
        $shipment = $detail?->shipment;
        if (! $shipment) {
            return response()->json(['message' => 'Ese código no pertenece a este manifiesto.'], 404);
        }

        if (in_array($shipment->status, ShipmentDispatchService::CLOSED_STATUSES, true)) {
            return response()->json([
                'message' => 'El envío ya está cerrado ('.$shipment->status.').',
                'shipment' => $shipment,
            ], 422);
        }

        $shipment = app(ShipmentDispatchService::class)
            ->applyStatus($shipment, 'delivered', 'Entrega confirmada por escaneo en hub');

        return response()->json([
            'shipment' => $shipment,
            'message' => 'Entrega confirmada: '.$code,
        ]);
    }

    /** Registra un ajuste de inventario (solo anexado). */
    public function storeAdjustment(Request $request, Manifest $manifest): JsonResponse
    {
        $data = $request->validate([
            'codigo' => ['required', 'string', 'max:100'],
            'type' => ['required', 'in:FALTANTE,SOBRANTE,AVERIADO,OTRO'],
            'reason' => ['required', 'string', 'max:500'],
            'expected_value' => ['nullable', 'string', 'max:100'],
            'actual_value' => ['nullable', 'string', 'max:100'],
            'evidence' => ['nullable', 'image', 'max:8192'],
        ]);

        $meta = [
            'expected_value' => $data['expected_value'] ?? null,
            'actual_value' => $data['actual_value'] ?? null,
        ];
        if ($request->hasFile('evidence')) {
            $meta['evidence_path'] = $request->file('evidence')->store('hub-evidence', 'public');
        }

        $adjustment = $this->service->storeAdjustment(
            $manifest, $data['codigo'], $data['type'], $data['reason'], $request->user(), $meta
        );

        return response()->json($adjustment, 201);
    }

    /** Supervisor aprueba o rechaza un ajuste pendiente. */
    public function resolveAdjustment(Request $request, ManifestAdjustment $adjustment): JsonResponse
    {
        $data = $request->validate([
            'approve' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $adjustment = $this->service->resolveAdjustment(
            $adjustment, $data['approve'], $data['reason'] ?? null, $request->user()
        );

        return response()->json($adjustment);
    }

    /** Bitácora propia del operario: escaneos registrados por el usuario actual. */
    public function myScans(Request $request): JsonResponse
    {
        $scans = ManifestHubScan::where('scanned_by', $request->user()->id)
            ->with('manifest:id,code,status')
            ->orderByDesc('scanned_at')
            ->limit(300)
            ->get()
            ->map(fn (ManifestHubScan $s) => [
                'id' => $s->id,
                'codigo' => $s->tracking_code,
                'fase' => $s->phase,
                'notas' => $s->notes,
                'ubicacion' => $s->location,
                'condicion' => $s->condition,
                'fecha' => $s->scanned_at?->toISOString(),
                'manifiestoId' => $s->manifest_id,
                'manifiesto' => $s->manifest?->code,
            ])->values();

        return response()->json($scans);
    }
}
