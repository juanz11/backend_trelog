<?php

namespace App\Services\Lockers;

use App\Models\Compartment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Adaptador REST genérico: POST /stations/{station}/compartments/{comp}/{action}
 * autenticado con bearer token. Sirve de referencia para el adapter real del
 * fabricante cuando se defina la marca.
 */
class HttpLockerGateway implements LockerGateway
{
    public function openDoor(Compartment $compartment): bool
    {
        return $this->post($compartment, 'open');
    }

    public function revokeAccess(Compartment $compartment): bool
    {
        return $this->post($compartment, 'revoke');
    }

    public function pushCredential(Compartment $compartment, string $credential, \DateTimeInterface $expiresAt): bool
    {
        return $this->post($compartment, 'credentials', [
            'pin' => $credential,
            'expires_at' => $expiresAt->format('c'),
        ]);
    }

    private function post(Compartment $compartment, string $action, array $payload = []): bool
    {
        $base = rtrim((string) config('lockers.http.base_url'), '/');
        if ($base === '') {
            return false;
        }

        $station = $compartment->station?->external_id ?? $compartment->station_id;
        $comp = $compartment->external_id ?? $compartment->id;

        try {
            $res = Http::baseUrl($base)
                ->withToken((string) config('lockers.http.token'))
                ->timeout((int) config('lockers.http.timeout', 8))
                ->acceptJson()
                ->post("/stations/{$station}/compartments/{$comp}/{$action}", $payload);

            if (! $res->successful()) {
                Log::warning("locker: {$action} compartimento {$compartment->id} → HTTP {$res->status()}");
            }

            return $res->successful();
        } catch (\Throwable $e) {
            Log::warning("locker: {$action} compartimento {$compartment->id} falló: {$e->getMessage()}");

            return false;
        }
    }
}
