<?php

namespace App\Http\Controllers;

use App\Mail\BulkImportSummaryMail;
use App\Models\BulkImport;
use App\Models\Manifest;
use App\Models\ManifestDetail;
use App\Models\Shipment;
use App\Services\CompanyContractService;
use App\Services\ManifestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Carga masiva de envíos: recibe filas de un Excel/CSV/XML (o texto crudo)
 * y las normaliza al formato de Shipment usando Gemini. Cada fila = 1 viaje;
 * el peso no aplica para clientes por contrato (se factura por cantidad).
 */
class BulkImportController extends Controller
{
    private const SCHEMA = [
        'origin' => 'ciudad/país de origen del envío',
        'destination' => 'ciudad/país de destino',
        'sender_name' => 'nombre del remitente',
        'sender_company' => 'empresa remitente',
        'sender_address' => 'dirección remitente',
        'sender_city' => 'ciudad remitente',
        'sender_country' => 'país remitente (código ISO, ej DO, CR, US)',
        'sender_zip' => 'código postal remitente',
        'sender_phone' => 'teléfono remitente',
        'sender_email' => 'email remitente',
        'recipient_name' => 'nombre del destinatario',
        'recipient_company' => 'empresa destinataria',
        'recipient_address' => 'dirección destinatario',
        'recipient_city' => 'ciudad destinatario',
        'recipient_country' => 'país destinatario (código ISO)',
        'recipient_zip' => 'código postal destinatario',
        'recipient_phone' => 'teléfono destinatario',
        'recipient_email' => 'email destinatario',
        'service_type' => 'siempre "Terrestre"',
        'delivery_mode' => '"standard" o "same_day"',
        'notes' => 'notas/referencia del envío',
    ];

    /** La carga masiva es exclusiva de clientes corporativos (miembros de
     *  empresa: ejecutivo o agente) y del personal operativo. */
    private function corporateOnly(Request $request): ?JsonResponse
    {
        $user = $request->user();
        $isStaff = $user->hasAnyRole(['admin', 'operations', 'ops_supervisor']);
        $isCompany = app(CompanyContractService::class)->company($user) !== null;
        if ($isStaff || $isCompany) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'La carga masiva está disponible solo para clientes corporativos.',
        ], 403);
    }

    public function parse(Request $request): JsonResponse
    {
        if ($resp = $this->corporateOnly($request)) {
            return $resp;
        }

        $data = $request->validate([
            'filename' => 'nullable|string|max:255',
            'rows' => 'nullable|array|max:2000',
            'rows.*' => 'array',
            'raw_text' => 'nullable|string|max:400000',
            'sender_defaults' => 'nullable|array',
        ]);

        $rows = $data['rows'] ?? null;
        $rawText = $data['raw_text'] ?? null;
        if ((! is_array($rows) || ! count($rows)) && ! $rawText) {
            return response()->json(['success' => false, 'message' => 'No se recibieron datos para procesar.'], 422);
        }
        if (is_array($rows) && count($rows) > 500) {
            return response()->json(['success' => false, 'message' => 'Máximo 500 filas por carga. Divida el archivo.'], 422);
        }

        $companyName = app(CompanyContractService::class)->company($request->user())?->name;
        $defaults = $data['sender_defaults'] ?? [];

        $ai = $this->askGemini($rows, $rawText, $companyName, $defaults);
        if ($ai === null) {
            $ai = $this->heuristic($rows, $rawText, $defaults);
        }

        // Campos faltantes por fila: se calculan en servidor (determinista),
        // no dependemos de que la IA los reporte.
        $shipments = array_map(function (array $s) {
            $s['missing_fields'] = $this->missingFields($s);
            return $s;
        }, $ai['shipments'] ?? []);

        return response()->json([
            'success' => true,
            'shipments' => array_slice($shipments, 0, 500),
            'warnings' => $ai['warnings'] ?? [],
            'missing_columns' => $ai['missing_columns'] ?? [],
            'unrecognized_columns' => $ai['unrecognized_columns'] ?? [],
            'total_rows' => is_array($rows) ? count($rows) : null,
            'ai_used' => ($ai['source'] ?? 'heuristic') === 'gemini',
        ]);
    }

    /** Campos críticos vacíos en una fila normalizada. */
    private function missingFields(array $s): array
    {
        $required = ['recipient_name', 'recipient_phone', 'recipient_address', 'recipient_city', 'destination'];
        $missing = [];
        foreach ($required as $f) {
            if (! isset($s[$f]) || trim((string) $s[$f]) === '') {
                $missing[] = $f;
            }
        }
        return $missing;
    }

    private function askGemini(?array $rows, ?string $rawText, ?string $companyName, array $defaults): ?array
    {
        $apiKey = env('GEMINI_API_KEY');
        $model = env('GEMINI_MODEL', 'gemini-2.0-flash');
        if (! $apiKey) {
            return null;
        }

        $schemaJson = json_encode(self::SCHEMA, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $input = is_array($rows)
            ? "Columnas y filas (JSON):\n" . json_encode(array_slice($rows, 0, 200), JSON_UNESCAPED_UNICODE)
            : "Contenido crudo del archivo:\n" . mb_substr((string) $rawText, 0, 120000);

        $prompt = <<<PROMPT
Eres un normalizador de datos para una plataforma logística (TR3SLOG). Recibirás datos de envíos en formato arbitrario (Excel/CSV/XML convertido a texto).

{$input}

TAREA: convierte CADA fila/registro en un objeto JSON con exactamente estas claves (usa null cuando no haya dato):
{$schemaJson}

REGLAS:
- Cada fila = UN viaje/envío. No inventes datos: si un campo no existe en el origen, pon null.
- El cliente factura por CANTIDAD DE VIAJES: el peso NO aplica. No incluyas peso ni dimensiones; el sistema los tomará como 0.
- service_type debe ser "Terrestre"; delivery_mode "standard" salvo que indique lo contrario.
- Si hay columnas con datos del cliente final (nombre, teléfono, dirección de destino), mapea a recipient_*.
- Si hay datos de quién envía (empresa, dirección propia), mapea a sender_*.
- Nombres de columnas pueden estar en español, inglés o chino; interpreta sinónimos (ej: "destinatario", "receiver", "收件人" → recipient_name; "teléfono" → phone).
- Si el origen es ambiguo (varias ciudades), usa la más probable y añádelo a warnings.
- REMITENTE POR DEFECTO de la empresa: {$companyName}. Campos sender no encontrados en el archivo: {$this->jsonOrEmpty($defaults)} — úsalos como base para sender_* cuando el archivo no los traiga.
- AUTOCOMPLETA lo que puedas inferir con confianza: país por defecto "DO" si el archivo es dominicano, service_type "Terrestre", delivery_mode "standard", y campos sender_* desde los datos del remitente por defecto cuando el archivo no los traiga. Solo deja null lo realmente desconocido.
- Para CADA envío incluye "missing_fields": array con los nombres de los campos críticos que quedaron vacíos entre ["recipient_name","recipient_phone","recipient_address","recipient_city","destination"].
- Devuelve SOLO JSON válido con esta forma exacta, sin markdown:
{"shipments":[{...,"missing_fields":["recipient_phone"]}],"warnings":["..."],"missing_columns":["datos críticos ausentes en todo el archivo"],"unrecognized_columns":["nombres de columnas del archivo original que no aportaron ningún dato al envío"]}
PROMPT;

        $parsed = null;
        foreach (array_unique([$model, 'gemini-3.5-flash-lite', 'gemini-flash-lite-latest', 'gemini-3.8-flash']) as $tryModel) {
            for ($attempt = 0; $attempt < 3 && $parsed === null; $attempt++) {
                if ($attempt > 0) {
                    sleep(2 * $attempt); // backoff ante 503 / alta demanda
                }
                $parsed = $this->callGemini($apiKey, $tryModel, $prompt);
            }
            if ($parsed !== null) {
                break;
            }
        }

        if ($parsed === null) {
            return null;
        }
        $parsed['source'] = 'gemini';
        return $parsed;
    }

    private function callGemini(string $apiKey, string $model, string $prompt): ?array
    {
        try {
            $res = Http::timeout(90)->post(
                "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}",
                [
                    'contents' => [['parts' => [['text' => $prompt]]]],
                    'generationConfig' => ['temperature' => 0.1, 'responseMimeType' => 'application/json'],
                ]
            );

            if (! $res->ok()) {
                Log::warning("Gemini bulk parse failed ({$model}): " . $res->status() . ' ' . mb_substr($res->body(), 0, 300));
                return null;
            }

            $text = $res->json('candidates.0.content.parts.0.text');
            $parsed = json_decode($text, true);
            if (! is_array($parsed) || ! isset($parsed['shipments'])) {
                return null;
            }
            return $parsed;
        } catch (\Throwable $e) {
            Log::warning("Gemini bulk parse exception ({$model}): " . $e->getMessage());
            return null;
        }
    }

    /** Mapeo heurístico de respaldo si Gemini no está disponible. */
    private function heuristic(?array $rows, ?string $rawText, array $defaults): array
    {
        $shipments = [];
        $warnings = ['IA no disponible: se usó mapeo automático básico. Revise los datos antes de importar.'];
        $missing = [];
        $unrecognized = [];

        // Columnas del archivo que ningún campo reconoce.
        $knownNeedles = ['origen', 'origin', 'from', 'sale', 'destino', 'destination', 'to', 'city', 'ciudad',
            'nombre', 'name', 'destinatario', 'destinataria', 'receiver', 'cliente', 'tel', 'phone', 'celular', 'whatsapp',
            'movil', 'direccion', 'address', 'addr', 'pais', 'country', 'nacionalidad', 'email', 'correo',
            'e-mail', 'mail', 'nota', 'note', 'referencia', 'ref', 'orden', 'pedido',
            'empresa', 'company', 'compania', 'negocio', 'business'];

        $hit = fn (string $header, string $needle) => mb_strlen($needle) <= 3
            // agujas cortas con límite de "palabra": "to" no debe casar "dato"
            ? (bool) preg_match('/(^|[^a-z0-9])' . preg_quote($needle, '/') . '/', $this->normHeader($header))
            : str_contains($this->normHeader($header), $needle);

        if (is_array($rows)) {
            $headers = array_keys($rows[0] ?? []);
            foreach ($headers as $h) {
                foreach ($knownNeedles as $n) {
                    if ($hit((string) $h, $n)) { continue 2; }
                }
                $unrecognized[] = (string) $h;
            }
        }

        if (is_array($rows)) {
            foreach ($rows as $row) {
                // Columnas marcadas como origen/remitente no alimentan campos
                // del destinatario (ni al revés).
                $originMarks = ['origen', 'origin', 'remitente', 'sender'];
                $get = function (array $needles, array $exclude = []) use ($row, $hit) {
                    foreach ($row as $k => $v) {
                        $nk = $this->normHeader((string) $k);
                        foreach ($exclude as $x) {
                            if (str_contains($nk, $x)) {
                                continue 2;
                            }
                        }
                        foreach ($needles as $n) {
                            if ($hit((string) $k, $n)) {
                                return $v;
                            }
                        }
                    }
                    return null;
                };
                $shipments[] = [
                    'origin' => $get(['origen', 'origin', 'from', 'sale']) ?: ($defaults['city'] ?? null),
                    'destination' => $get(['destino', 'destination', 'destinatario ciudad', 'to', 'city', 'ciudad'], $originMarks),
                    'recipient_name' => $get(['nombre', 'name', 'destinatario', 'destinataria', 'receiver', 'cliente'], [...$originMarks, 'empresa', 'company', 'compania']),
                    'recipient_phone' => $get(['tel', 'phone', 'celular', 'whatsapp', 'movil', 'telefono'], $originMarks),
                    'recipient_company' => $get(['empresa', 'company', 'compania', 'negocio', 'business'], $originMarks),
                    'recipient_address' => $get(['direccion', 'address', 'addr'], $originMarks),
                    'recipient_city' => $get(['ciudad', 'city'], $originMarks),
                    'recipient_country' => $get(['pais', 'country', 'nacionalidad'], $originMarks),
                    'recipient_email' => $get(['email', 'correo', 'e-mail', 'mail'], $originMarks),
                    'notes' => $get(['nota', 'note', 'referencia', 'ref', 'orden', 'pedido']),
                    'service_type' => 'Terrestre',
                    'delivery_mode' => 'standard',
                ];
            }
        }

        // Datos críticos ausentes en TODAS las filas del archivo.
        foreach (['recipient_name', 'recipient_phone', 'recipient_address', 'recipient_city', 'destination'] as $f) {
            if ($shipments && ! array_filter($shipments, fn ($s) => isset($s[$f]) && trim((string) $s[$f]) !== '')) {
                $missing[] = $f;
            }
        }

        return ['shipments' => $shipments, 'warnings' => $warnings, 'missing_columns' => $missing, 'unrecognized_columns' => $unrecognized, 'source' => 'heuristic'];
    }

    /** Normaliza un encabezado para el match: minúsculas y sin acentos. */
    private function normHeader(string $h): string
    {
        return strtr(mb_strtolower($h), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'ü' => 'u', 'ñ' => 'n',
        ]);
    }

    private function jsonOrEmpty(array $data): string
    {
        $clean = array_filter($data, fn ($v) => $v !== null && $v !== '');
        return $clean ? json_encode($clean, JSON_UNESCAPED_UNICODE) : 'ninguno';
    }

    /** Crea el lote antes de importar: el front luego marca cada envío con bulk_import_id. */
    public function store(Request $request): JsonResponse
    {
        if ($resp = $this->corporateOnly($request)) {
            return $resp;
        }

        $data = $request->validate([
            'filename' => 'nullable|string|max:255',
            'total_rows' => 'nullable|integer|min:0|max:2000',
        ]);

        $import = BulkImport::create([
            'user_id' => $request->user()->id,
            'company_id' => app(CompanyContractService::class)->company($request->user())?->id,
            'filename' => $data['filename'] ?? null,
            'total_rows' => $data['total_rows'] ?? 0,
            'status' => BulkImport::STATUS_PROCESSING,
        ]);

        return response()->json($import, 201);
    }

    /** Cierra el lote con los conteos finales del front. */
    public function update(Request $request, BulkImport $bulkImport): JsonResponse
    {
        if ($resp = $this->corporateOnly($request)) {
            return $resp;
        }

        if ($bulkImport->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Este lote no te pertenece.'], 403);
        }

        $data = $request->validate([
            'failed_count' => 'nullable|integer|min:0',
            'status' => 'nullable|string|in:processing,done,done_with_errors,failed',
        ]);

        $failed = $data['failed_count'] ?? $bulkImport->failed_count;
        $created = $bulkImport->shipments()->count();
        $status = $data['status'] ?? ($failed > 0 ? BulkImport::STATUS_DONE_WITH_ERRORS : BulkImport::STATUS_DONE);

        $wasProcessing = $bulkImport->status === BulkImport::STATUS_PROCESSING;
        $bulkImport->update([
            'created_count' => $created,
            'failed_count' => $failed,
            'status' => $status,
        ]);

        $email = $bulkImport->user?->email;
        if ($wasProcessing && $created > 0 && $email && $status !== BulkImport::STATUS_PROCESSING) {
            try {
                Mail::to($email)->send(new BulkImportSummaryMail($bulkImport));
            } catch (\Throwable $e) {
                Log::warning("No se pudo enviar el resumen de la carga masiva {$bulkImport->id}: {$e->getMessage()}");
            }
        }

        return response()->json($bulkImport->fresh());
    }

    /**
     * Listado de cargas masivas con sus destinos.
     * Operations/admin ven todas; el cliente corporativo ve solo las suyas.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = BulkImport::with([
            'user:id,name,email',
            'company:id,name',
            'manifests:id,bulk_import_id,code,status',
            'shipments:id,bulk_import_id,tracking_number,origin,destination,recipient_name,recipient_phone,recipient_address,recipient_city,recipient_country,notes,status',
        ])->orderByDesc('created_at');

        if (! $user->can('dispatch.manage') && ! $user->can('users.view')) {
            $query->where('user_id', $user->id);
        }

        $imports = $query->limit(200)->get();

        // Manifiesto vigente (último) de cada envío del lote.
        $shipmentIds = $imports->flatMap(fn ($b) => $b->shipments->pluck('id'))->all();
        $current = ManifestDetail::with('manifest:id,code,status')
            ->whereIn('shipment_id', $shipmentIds)
            ->orderBy('id')
            ->get()
            ->keyBy('shipment_id');

        $imports->each(fn (BulkImport $b) => $b->shipments->each(function (Shipment $s) use ($current) {
            $m = $current->get($s->id)?->manifest;
            $s->setAttribute('manifest_id', $m?->id);
            $s->setAttribute('manifest_code', $m?->code);
            $s->setAttribute('manifest_status', $m?->status);
        }));

        return response()->json($imports);
    }

    /**
     * Operaciones: crea un manifiesto "masivo" con los envíos del lote que
     * aún no están en un manifiesto abierto (o solo con los indicados).
     */
    public function manifest(Request $request, BulkImport $bulkImport, ManifestService $service): JsonResponse
    {
        $data = $request->validate([
            'shipment_ids' => 'nullable|array',
            'shipment_ids.*' => 'integer',
            'ruta' => 'nullable|in:'.implode(',', Manifest::ROUTES),
        ]);

        $closed = [Manifest::STATUS_COMPLETADO, Manifest::STATUS_COMPLETADO_CON_INCIDENCIAS, Manifest::STATUS_TRANSFERIDO];
        $shipments = $bulkImport->shipments()
            ->whereNotIn('status', ['delivered', 'entregado', 'entregada', 'cancelled', 'cancelado', 'returned', 'devuelto', 'cancel_requested'])
            ->whereDoesntHave('manifestDetail', fn ($q) => $q->whereHas('manifest', fn ($m) => $m->whereNotIn('status', $closed)))
            ->when(! empty($data['shipment_ids']), fn ($q) => $q->whereIn('id', $data['shipment_ids']))
            ->orderBy('id')
            ->get(['id', 'tracking_number']);

        if ($shipments->isEmpty()) {
            return response()->json(['message' => 'No hay envíos pendientes de manifestar en esta carga.'], 422);
        }

        $prefix = 'MAS-L'.str_pad((string) $bulkImport->id, 4, '0', STR_PAD_LEFT).'-';
        $n = $bulkImport->manifests()->count() + 1;
        while (Manifest::where('code', $prefix.$n)->exists()) {
            $n++;
        }

        $manifest = $service->create(
            $shipments->map(fn (Shipment $s) => ['tracking_code' => $s->tracking_number, 'shipment_id' => $s->id])->all(),
            $request->user(),
            null,
            $prefix.$n,
            $data['ruta'] ?? null
        );

        return response()->json($manifest->toApi(), 201);
    }
}
