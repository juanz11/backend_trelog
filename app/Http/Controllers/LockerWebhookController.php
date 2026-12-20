<?php

namespace App\Http\Controllers;

use App\Models\Compartment;
use App\Models\CustodySession;
use App\Models\Station;
use App\Services\CustodyStateMachine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Webhooks entrantes del hardware de lockers: heartbeat de conectividad,
 * eventos de puerta (alimentan la máquina de custodia) y presencia de
 * llave. Autenticado por secreto compartido X-Locker-Token.
 */
class LockerWebhookController extends Controller
{
    private const EVENTS = [
        'heartbeat', 'door_opened', 'door_closed', 'key_present', 'key_absent',
    ];

    public function handle(Request $request): JsonResponse
    {
        $secret = config('lockers.webhook_secret');
        if ($secret && ! hash_equals($secret, (string) $request->header('X-Locker-Token'))) {
            return response()->json(['message' => 'unauthorized'], 401);
        }

        $data = $request->validate([
            'station' => ['required', 'string', 'max:100'],
            'compartment' => ['nullable', 'string', 'max:100'],
            'event' => ['required', Rule::in(self::EVENTS)],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $station = Station::where('external_id', $data['station'])
            ->orWhere('code', $data['station'])
            ->first();

        if (! $station) {
            return response()->json(['message' => 'station_not_found'], 404);
        }

        $station->forceFill(['last_seen_at' => now()])->save();

        if ($data['event'] === 'heartbeat') {
            return response()->json(['ok' => true]);
        }

        $compartment = $station->compartments()
            ->where(fn ($q) => $q
                ->where('external_id', $data['compartment'])
                ->orWhere('label', $data['compartment']))
            ->first();

        if (! $compartment) {
            return response()->json(['message' => 'compartment_not_found'], 404);
        }

        if (in_array($data['event'], ['key_present', 'key_absent'], true)) {
            $compartment->forceFill(['key_present' => $data['event'] === 'key_present'])->save();

            return response()->json(['ok' => true]);
        }

        // Eventos de puerta: se aplican a las sesiones abiertas del
        // compartimento; eventos repetidos son idempotentes.
        $machine = app(CustodyStateMachine::class);
        $event = $data['event'] === 'door_opened'
            ? CustodyStateMachine::EVENT_DOOR_OPENED
            : CustodyStateMachine::EVENT_DOOR_CLOSED;

        $applied = 0;
        CustodySession::where('compartment_id', $compartment->id)
            ->open()
            ->get()
            ->each(function (CustodySession $session) use ($machine, $event, $data, &$applied) {
                try {
                    $machine->apply($session, $event, ['occurred_at' => $data['occurred_at'] ?? null]);
                    $applied++;
                } catch (\Throwable) {
                    // evento no válido para el estado actual: se ignora
                }
            });

        return response()->json(['ok' => true, 'sessions_updated' => $applied]);
    }
}
