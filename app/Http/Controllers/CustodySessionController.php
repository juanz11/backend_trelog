<?php

namespace App\Http\Controllers;

use App\Models\Compartment;
use App\Models\CustodyLog;
use App\Models\CustodySession;
use App\Models\DeliveryRoute;
use App\Services\CustodyStateMachine;
use App\Services\SignatureService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustodySessionController extends Controller
{
    public function __construct(
        private CustodyStateMachine $machine,
        private SignatureService $signatures,
    ) {}

    /** Sesiones de custodia del chofer autenticado. */
    public function index(Request $request): JsonResponse
    {
        $sessions = CustodySession::where('driver_id', $request->user()->id)
            ->with(['compartment:id,station_id,label,status', 'compartment.station:id,code,name'])
            ->latest()
            ->get();

        return response()->json($sessions);
    }

    /** Registra un ítem sellado en un compartimento a la espera de retiro. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'compartment_id' => ['required', 'exists:compartments,id'],
            'item_type' => ['required', Rule::in(CustodyLog::ITEM_TYPES)],
            'route_id' => ['nullable', 'exists:routes,id'],
        ]);

        try {
            $session = $this->machine->openSession(
                Compartment::findOrFail($data['compartment_id']),
                $request->user(),
                $data['item_type'],
                isset($data['route_id']) ? DeliveryRoute::find($data['route_id']) : null,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($session, 201);
    }

    /**
     * Genera el PIN/QR temporal de devolución para que el chofer abra el
     * locker y deposite el ítem. Solo para sesiones donde el chofer aún
     * tiene la custodia (in_possession / return_open).
     */
    public function returnCode(Request $request, CustodySession $session): JsonResponse
    {
        abort_unless($session->driver_id === $request->user()->id, 403);

        if (! in_array($session->state, [CustodySession::STATE_IN_POSSESSION, CustodySession::STATE_RETURN_OPEN], true)) {
            return response()->json([
                'message' => 'El ítem no está en custodia del chofer.',
                'state' => $session->state,
            ], 422);
        }

        $issued = app(\App\Services\AccessCodeService::class)->issue(
            $session->compartment,
            $request->user(),
        );

        return response()->json([
            'compartment_id' => $session->compartment_id,
            'pin' => $issued['pin'],
            'qr_payload' => $issued['qr_payload'],
            'expires_at' => $issued['code']->expires_at?->toIso8601String(),
        ], 201);
    }

    /**
     * Modo contingencia: si un locker pierde conexión, Operations autoriza
     * la entrega/retiro manual del ítem. La transición pasa por la máquina
     * de estados igual que una confirmación normal, pero el custody log
     * queda marcado manual_release + authorized_by (trazable en auditoría).
     */
    public function manualRelease(Request $request, CustodySession $session): JsonResponse
    {
        $data = $request->validate([
            'event' => ['required', Rule::in([
                CustodyStateMachine::EVENT_ITEM_REMOVED,
                CustodyStateMachine::EVENT_ITEM_RETURNED,
            ])],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $session = $this->machine->apply($session, $data['event'], [
                'manual_release' => true,
                'authorized_by' => $request->user()->id,
                'reason' => $data['reason'],
            ]);
        } catch (DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'state' => $session->fresh()->state,
            ], 422);
        }

        return response()->json($session);
    }

    /** Sesiones de custodia abiertas para Operations (por compartimento). */
    public function opsIndex(Request $request): JsonResponse
    {
        $query = CustodySession::with(['driver:id,name', 'compartment:id,station_id,label', 'compartment.station:id,code,name'])
            ->open()
            ->latest();

        if ($request->filled('compartment_id')) {
            $query->where('compartment_id', $request->integer('compartment_id'));
        }

        return response()->json($query->limit(100)->get());
    }

    /**
     * Reporta un evento a la máquina de estados. door_closed, item_removed
     * e item_returned llegan desde la app/estación; door_opened también
     * puede reportarse aquí aunque normalmente lo dispara el consumo del
     * código de acceso.
     */
    public function event(Request $request, CustodySession $session): JsonResponse
    {
        abort_unless($session->driver_id === $request->user()->id, 403);

        $data = $request->validate([
            'event' => ['required', Rule::in(CustodyStateMachine::EVENTS)],
            'signature' => ['nullable', 'image', 'mimes:png,jpg,jpeg,svg,webp', 'max:4096'],
            'signature_base64' => ['nullable', 'string', 'max:6000000'],
            'signature_hash' => ['nullable', 'string', 'size:64'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $signature = null;
        if ($request->hasFile('signature')) {
            $signature = $this->signatures->captureFile($request->file('signature'), $request->user(), $session);
        } elseif (! empty($data['signature_base64'])) {
            $signature = $this->signatures->captureBase64($data['signature_base64'], $request->user(), $session);
        }
        if ($signature) {
            $data['signature_hash'] = $signature->hash;
        }

        $lastLogId = $session->logs()->max('id') ?? 0;

        try {
            $session = $this->machine->apply($session, $data['event'], $data);
        } catch (DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'state' => $session->fresh()->state,
                'allowed_events' => $this->machine->allowedEvents($session->fresh()->state),
            ], 422);
        }

        // Vincula la firma recién capturada al log de custodia que generó
        // este evento (si la transición produjo uno).
        if ($signature) {
            $log = $session->logs()->where('id', '>', $lastLogId)->latest('id')->first();
            if ($log) {
                $signature->forceFill(['custody_log_id' => $log->id])->save();
            }
        }

        return response()->json($session);
    }
}
