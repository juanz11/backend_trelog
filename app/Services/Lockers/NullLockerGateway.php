<?php

namespace App\Services\Lockers;

use App\Models\Compartment;
use Illuminate\Support\Facades\Log;

/** Sin hardware conectado: registra los comandos en log y no falla. */
class NullLockerGateway implements LockerGateway
{
    public function openDoor(Compartment $compartment): bool
    {
        Log::info("locker: openDoor compartimento {$compartment->id} ({$compartment->label})");

        return true;
    }

    public function revokeAccess(Compartment $compartment): bool
    {
        Log::info("locker: revokeAccess compartimento {$compartment->id} ({$compartment->label})");

        return true;
    }

    public function pushCredential(Compartment $compartment, string $credential, \DateTimeInterface $expiresAt): bool
    {
        Log::info("locker: pushCredential compartimento {$compartment->id}");

        return true;
    }
}
