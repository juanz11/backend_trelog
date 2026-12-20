<?php

namespace App\Services;

use App\Models\Compartment;
use App\Models\CustodyLog;
use App\Models\CustodySession;
use App\Models\DeliveryRoute;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Máquina de estados de custodia por compartimento.
 *
 * Separa los eventos de puerta (door_opened / door_closed) de los cambios
 * de custodia reales (item_removed / item_returned): abrir el compartimento
 * NO transfiere la custodia — solo lo hace la confirmación de retiro o
 * devolución. Así se evitan falsos positivos (abrir y cerrar sin tocar nada).
 *
 * Solo las transiciones de custodia escriben en custody_logs (inmutable).
 */
class CustodyStateMachine
{
    public const EVENT_DOOR_OPENED = 'door_opened';
    public const EVENT_DOOR_CLOSED = 'door_closed';
    public const EVENT_ITEM_REMOVED = 'item_removed';
    public const EVENT_ITEM_RETURNED = 'item_returned';

    public const EVENTS = [
        self::EVENT_DOOR_OPENED,
        self::EVENT_DOOR_CLOSED,
        self::EVENT_ITEM_REMOVED,
        self::EVENT_ITEM_RETURNED,
    ];

    /**
     * Transiciones de contingencia: solo válidas con contexto
     * manual_release (autorización de Operations cuando el locker no
     * responde y la puerta nunca reportó apertura).
     */
    private const MANUAL_TRANSITIONS = [
        CustodySession::STATE_SEALED => [
            self::EVENT_ITEM_REMOVED => CustodySession::STATE_IN_POSSESSION,
        ],
        CustodySession::STATE_IN_POSSESSION => [
            self::EVENT_ITEM_RETURNED => CustodySession::STATE_RETURNED,
        ],
    ];

    /** Eventos que sí modifican la custodia y generan CustodyLog. */
    private const CUSTODY_EVENTS = [
        self::EVENT_ITEM_REMOVED => CustodyLog::ACTION_REMOVED,
        self::EVENT_ITEM_RETURNED => CustodyLog::ACTION_RETURNED,
    ];

    /** Transiciones que cambian el estado de la sesión. */
    private const TRANSITIONS = [
        CustodySession::STATE_SEALED => [
            self::EVENT_DOOR_OPENED => CustodySession::STATE_OPEN,
        ],
        CustodySession::STATE_OPEN => [
            self::EVENT_DOOR_CLOSED => CustodySession::STATE_SEALED,
            self::EVENT_ITEM_REMOVED => CustodySession::STATE_IN_POSSESSION,
        ],
        CustodySession::STATE_IN_POSSESSION => [
            self::EVENT_DOOR_OPENED => CustodySession::STATE_RETURN_OPEN,
        ],
        CustodySession::STATE_RETURN_OPEN => [
            self::EVENT_DOOR_CLOSED => CustodySession::STATE_IN_POSSESSION,
            self::EVENT_ITEM_RETURNED => CustodySession::STATE_RETURNED,
        ],
    ];

    /**
     * Reportes idempotentes: se aceptan sin cambiar estado (sensores o apps
     * que reenvían el mismo evento) y nunca generan un segundo CustodyLog.
     */
    private const IDEMPOTENT = [
        CustodySession::STATE_SEALED => [self::EVENT_DOOR_CLOSED],
        CustodySession::STATE_OPEN => [self::EVENT_DOOR_OPENED],
        CustodySession::STATE_IN_POSSESSION => [self::EVENT_DOOR_CLOSED, self::EVENT_ITEM_REMOVED],
        CustodySession::STATE_RETURN_OPEN => [self::EVENT_DOOR_OPENED],
        CustodySession::STATE_RETURNED => [self::EVENT_DOOR_CLOSED, self::EVENT_ITEM_RETURNED],
    ];

    /**
     * Abre una sesión de custodia: el ítem queda sellado en el compartimento
     * a la espera de retiro por el chofer.
     */
    public function openSession(Compartment $compartment, User $driver, string $itemType, ?DeliveryRoute $route = null): CustodySession
    {
        if (! in_array($itemType, CustodyLog::ITEM_TYPES, true)) {
            throw new InvalidArgumentException("Tipo de ítem desconocido: {$itemType}");
        }

        return DB::transaction(function () use ($compartment, $driver, $itemType, $route) {
            $existing = CustodySession::where('compartment_id', $compartment->id)
                ->where('item_type', $itemType)
                ->open()
                ->lockForUpdate()
                ->first();

            if ($existing) {
                throw new DomainException("Ya existe una sesión de custodia abierta para '{$itemType}' en este compartimento.");
            }

            return CustodySession::create([
                'compartment_id' => $compartment->id,
                'driver_id' => $driver->id,
                'route_id' => $route?->id,
                'item_type' => $itemType,
                'state' => CustodySession::STATE_SEALED,
            ]);
        });
    }

    /**
     * Aplica un evento a la sesión. Los eventos de puerta solo cambian el
     * estado de la sesión; los de retiro/devolución además escriben el
     * CustodyLog inmutable. Contexto opcional: signature_hash, occurred_at.
     */
    public function apply(CustodySession $session, string $event, array $context = []): CustodySession
    {
        if (! in_array($event, self::EVENTS, true)) {
            throw new InvalidArgumentException("Evento desconocido: {$event}");
        }

        return DB::transaction(function () use ($session, $event, $context) {
            $session = CustodySession::lockForUpdate()->findOrFail($session->id);
            $next = self::TRANSITIONS[$session->state][$event]
                ?? (($context['manual_release'] ?? false)
                    ? self::MANUAL_TRANSITIONS[$session->state][$event] ?? null
                    : null);

            if ($next === null && ! in_array($event, self::IDEMPOTENT[$session->state] ?? [], true)) {
                throw new DomainException("Evento '{$event}' no válido en estado '{$session->state}'.");
            }

            $at = isset($context['occurred_at'])
                ? Carbon::parse($context['occurred_at'])
                : now();

            $updates = ['last_event' => $event, 'last_event_at' => $at];
            if ($event === self::EVENT_DOOR_OPENED) {
                $updates['door_opened_at'] = $at;
            }
            if ($next !== null) {
                $updates['state'] = $next;
                if ($next === CustodySession::STATE_RETURNED) {
                    $updates['returned_at'] = $at;
                }
            }
            $session->forceFill($updates)->save();

            if ($next !== null && isset(self::CUSTODY_EVENTS[$event])) {
                $this->recordCustody($session, self::CUSTODY_EVENTS[$event], $at, $context);
            }

            return $session->fresh();
        });
    }

    /**
     * El compartimento se abrió (código consumido, sensor de puerta, etc.).
     * Mueve a "puerta abierta" todas las sesiones activas del compartimento.
     * Devuelve cuántas sesiones se afectaron.
     */
    public function doorOpened(Compartment $compartment): int
    {
        return CustodySession::where('compartment_id', $compartment->id)
            ->open()
            ->get()
            ->sum(fn (CustodySession $session) => (int) $this->tryApply($session, self::EVENT_DOOR_OPENED));
    }

    /** Variante tolerante: ignora transiciones inválidas (eventos masivos). */
    private function tryApply(CustodySession $session, string $event): bool
    {
        try {
            $this->apply($session, $event);
            return true;
        } catch (DomainException) {
            return false;
        }
    }

    /** @return string[] Eventos que cambian el estado desde $state. */
    public function allowedEvents(string $state): array
    {
        return array_keys(self::TRANSITIONS[$state] ?? []);
    }

    /**
     * Escribe el log inmutable de custodia. signature_hash es el hash de la
     * evidencia (firma del chofer, payload de escaneo); si no se provee, se
     * deriva un hash del propio evento para mantener la cadena verificable.
     */
    private function recordCustody(CustodySession $session, string $action, CarbonInterface $at, array $context): void
    {
        CustodyLog::create([
            'custody_session_id' => $session->id,
            'item_type' => $session->item_type,
            'action' => $action,
            'driver_id' => $session->driver_id,
            'station_id' => $session->compartment?->station_id,
            'compartment_id' => $session->compartment_id,
            'route_id' => $session->route_id,
            'recorded_at' => $at,
            'signature_hash' => $context['signature_hash']
                ?? hash('sha256', json_encode([
                    'custody_session_id' => $session->id,
                    'action' => $action,
                    'at' => $at->toIso8601String(),
                ])),
            'manual_release' => (bool) ($context['manual_release'] ?? false),
            'authorized_by' => $context['authorized_by'] ?? null,
        ]);
    }
}
