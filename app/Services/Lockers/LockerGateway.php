<?php

namespace App\Services\Lockers;

use App\Models\Compartment;

/**
 * Contrato de comunicación con el hardware de lockers (fabricante TBD).
 * Cada vendor implementa este adapter: comandos de apertura/revocación y
 * envío de credenciales al dispositivo.
 */
interface LockerGateway
{
    /** Ordena la apertura física de la puerta del compartimento. */
    public function openDoor(Compartment $compartment): bool;

    /** Ordena al dispositivo invalidar las credenciales activas. */
    public function revokeAccess(Compartment $compartment): bool;

    /** Envía una credencial temporal (PIN/QR) al dispositivo. */
    public function pushCredential(Compartment $compartment, string $credential, \DateTimeInterface $expiresAt): bool;
}
