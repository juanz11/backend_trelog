<?php

namespace App\Http\Controllers;

use App\Models\Compartment;
use App\Models\User;
use App\Services\AccessCodeService;
use App\Services\CustodyStateMachine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccessCodeController extends Controller
{
    public function __construct(
        private AccessCodeService $codes,
        private CustodyStateMachine $custody,
    ) {}

    /** Emite un PIN + QR temporal para que un chofer abra un compartimento. */
    public function store(Request $request, Compartment $compartment): JsonResponse
    {
        $data = $request->validate([
            'driver_id' => ['required', 'exists:driver_profiles,user_id'],
            'valid_minutes' => ['nullable', 'integer', 'min:1', 'max:' . AccessCodeService::MAX_TTL_MINUTES],
        ]);

        $issued = $this->codes->issue(
            $compartment,
            User::findOrFail($data['driver_id']),
            (int) ($data['valid_minutes'] ?? AccessCodeService::DEFAULT_TTL_MINUTES),
            $request->user(),
        );

        return response()->json([
            'id' => $issued['code']->id,
            'compartment_id' => $compartment->id,
            'driver_id' => $issued['code']->driver_id,
            'pin' => $issued['pin'],
            'qr_payload' => $issued['qr_payload'],
            'expires_at' => $issued['code']->expires_at?->toIso8601String(),
            'single_use' => true,
        ], 201);
    }

    /** Revoca todos los códigos pendientes del compartimento (Operations). */
    public function destroy(Compartment $compartment): JsonResponse
    {
        $revoked = $this->codes->revokeActive($compartment);

        return response()->json([
            'compartment_id' => $compartment->id,
            'revoked' => $revoked,
        ]);
    }

    /** Compartimentos con un código activo (pendiente y vigente) emitido
     *  al chofer autenticado — alimenta el selector de la app. */
    public function compartments(Request $request): JsonResponse
    {
        $compartments = Compartment::query()
            ->select('id', 'station_id', 'label', 'status')
            ->with('station:id,code,name')
            ->whereHas('accessCodes', function ($q) use ($request) {
                $q->where('driver_id', $request->user()->id)
                    ->pending()
                    ->where('expires_at', '>', now());
            })
            ->orderBy('label')
            ->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'label' => $c->label,
                'status' => $c->status,
                'station' => $c->station ? [
                    'id' => $c->station->id,
                    'code' => $c->station->code,
                    'name' => $c->station->name,
                ] : null,
            ]);

        return response()->json($compartments);
    }

    /** El chofer verifica y consume su código (PIN o QR) en la estación. */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'compartment_id' => ['required', 'exists:compartments,id'],
            'code' => ['required_without:qr_payload', 'nullable', 'string', 'max:64'],
            'qr_payload' => ['required_without:code', 'nullable', 'string', 'max:128'],
        ]);

        $compartment = Compartment::findOrFail($data['compartment_id']);
        $outcome = $this->codes->consume(
            $compartment,
            $request->user(),
            $data['code'] ?? $data['qr_payload'],
        );

        if ($outcome['result'] === AccessCodeService::RESULT_BLOCKED) {
            return response()->json([
                'message' => 'Compartimento bloqueado por seguridad.',
                'compartment_status' => Compartment::STATUS_SECURITY_BLOCKED,
            ], 423);
        }

        if (! $outcome['code']) {
            return response()->json([
                'message' => 'Código inválido, expirado o ya utilizado.',
                'failed_attempts' => $compartment->fresh()->failed_attempts,
            ], 422);
        }

        $code = $outcome['code'];

        // Consumir el código abre la puerta: evento door_opened en la
        // máquina de custodia. NO implica retiro/devolución del ítem.
        $this->custody->doorOpened($compartment);

        return response()->json([
            'id' => $code->id,
            'compartment_id' => $compartment->id,
            'driver_id' => $code->driver_id,
            'used_at' => $code->used_at?->toIso8601String(),
        ]);
    }
}
