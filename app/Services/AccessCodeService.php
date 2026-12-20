<?php

namespace App\Services;

use App\Models\Compartment;
use App\Models\CompartmentAccessCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Códigos de acceso temporales de un solo uso para compartimentos.
 * Cada emisión revoca cualquier código activo previo del compartimento:
 * no existen códigos fijos ni reutilizables.
 */
class AccessCodeService
{
    public const DEFAULT_TTL_MINUTES = 15;
    public const MAX_TTL_MINUTES = 240;
    public const QR_PREFIX = 'TR3C:';

    public const RESULT_OK = 'ok';
    public const RESULT_INVALID = 'invalid';
    public const RESULT_BLOCKED = 'blocked';

    public const MAX_FAILED_ATTEMPTS = 5;
    public const FAIL_WINDOW_MINUTES = 15;

    /**
     * @return array{code: CompartmentAccessCode, pin: string, qr_payload: string}
     */
    public function issue(Compartment $compartment, User $driver, int $validMinutes = self::DEFAULT_TTL_MINUTES, ?User $actor = null): array
    {
        $pin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $qrPayload = self::QR_PREFIX . bin2hex(random_bytes(24));

        $code = DB::transaction(function () use ($compartment, $driver, $validMinutes, $actor, $pin, $qrPayload) {
            $this->revokeActive($compartment);

            return $compartment->accessCodes()->create([
                'driver_id' => $driver->id,
                'code_hash' => self::digest($pin),
                'qr_hash' => self::digest($qrPayload),
                'expires_at' => now()->addMinutes($validMinutes),
                'created_by' => $actor?->id,
            ]);
        });

        return ['code' => $code, 'pin' => $pin, 'qr_payload' => $qrPayload];
    }

    /**
     * Verifica y consume el código (PIN o payload QR). Un compartimento
     * bloqueado o con estación inactiva rechaza de inmediato; cada intento
     * erróneo se cuenta y, al superar el umbral, bloquea el compartimento.
     *
     * @return array{result: string, code: ?CompartmentAccessCode}
     */
    public function consume(Compartment $compartment, User $driver, string $credential): array
    {
        $compartment->loadMissing('station');

        if ($compartment->status === Compartment::STATUS_SECURITY_BLOCKED
            || ! ($compartment->station?->active ?? true)) {
            return ['result' => self::RESULT_BLOCKED, 'code' => null];
        }

        $digest = self::digest($credential);
        $code = $compartment->accessCodes()
            ->where('driver_id', $driver->id)
            ->pending()
            ->where('expires_at', '>', now())
            ->where(fn ($q) => $q->where('code_hash', $digest)->orWhere('qr_hash', $digest))
            ->latest()
            ->first();

        if (! $code) {
            $this->registerFailure($compartment);

            return [
                'result' => $compartment->fresh()->status === Compartment::STATUS_SECURITY_BLOCKED
                    ? self::RESULT_BLOCKED
                    : self::RESULT_INVALID,
                'code' => null,
            ];
        }

        $code->forceFill(['used_at' => now()])->save();
        $compartment->forceFill(['failed_attempts' => 0, 'last_failed_attempt_at' => null])->save();

        $this->lockerCommand(fn ($g) => $g->openDoor($compartment));

        return ['result' => self::RESULT_OK, 'code' => $code];
    }

    /**
     * Cuenta un intento erróneo (con ventana de 15 min) y bloquea el
     * compartimento al llegar al umbral. Devuelve el conteo actual.
     */
    public function registerFailure(Compartment $compartment): int
    {
        $windowExpired = ! $compartment->last_failed_attempt_at
            || $compartment->last_failed_attempt_at->lt(now()->subMinutes(self::FAIL_WINDOW_MINUTES));

        $attempts = $windowExpired ? 1 : $compartment->failed_attempts + 1;
        $compartment->forceFill([
            'failed_attempts' => $attempts,
            'last_failed_attempt_at' => now(),
        ])->save();

        if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
            $this->blockForSecurity($compartment, "Acceso bloqueado: {$attempts} intentos fallidos.");
        }

        return $attempts;
    }

    /** Bloqueo de seguridad: cambia el estado y revoca los códigos pendientes. */
    public function blockForSecurity(Compartment $compartment, string $reason): void
    {
        DB::transaction(function () use ($compartment, $reason) {
            $compartment->forceFill([
                'status' => Compartment::STATUS_SECURITY_BLOCKED,
                'blocked_reason' => $reason,
            ])->save();

            $this->revokeActive($compartment);
        });
    }

    /**
     * Revoca todos los códigos pendientes del compartimento (cambio de
     * vehículo/ruta, estación desactivada, nueva emisión). Devuelve cuántos.
     */
    public function revokeActive(Compartment $compartment): int
    {
        $revoked = $compartment->accessCodes()
            ->pending()
            ->update(['revoked_at' => now()]);

        if ($revoked > 0) {
            $this->lockerCommand(fn ($g) => $g->revokeAccess($compartment));
        }

        return $revoked;
    }

    /**
     * Los comandos al hardware nunca rompen el flujo: si el locker está
     * caído, el fallo se registra y la operación continúa (la
     * contingencia manual cubre ese caso).
     */
    private function lockerCommand(callable $command): void
    {
        try {
            $command(app(\App\Services\Lockers\LockerGateway::class));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("locker: comando falló: {$e->getMessage()}");
        }
    }

    /** Revoca los códigos pendientes de todos los compartimentos vinculados al manifiesto. */
    public function revokeForManifest(int $manifestId): int
    {
        return CompartmentAccessCode::query()
            ->pending()
            ->whereHas('compartment', fn ($q) => $q->where('manifest_id', $manifestId))
            ->update(['revoked_at' => now()]);
    }

    /** Expira (revoca) los códigos cuya ventana ya terminó. Devuelve cuántos. */
    public function expireOverdue(): int
    {
        return CompartmentAccessCode::query()
            ->pending()
            ->where('expires_at', '<=', now())
            ->update(['revoked_at' => now()]);
    }

    public static function digest(string $credential): string
    {
        return hash('sha256', $credential);
    }
}
