<?php

namespace App\Observers;

use App\Models\Manifest;
use App\Services\AccessCodeService;

class ManifestObserver
{
    private const CLOSED_STATUSES = [
        Manifest::STATUS_COMPLETADO,
        Manifest::STATUS_COMPLETADO_CON_INCIDENCIAS,
        Manifest::STATUS_TRANSFERIDO,
    ];

    /**
     * Cambio del chofer o vehículo asignado a la ruta, o cierre del
     * manifiesto → revoca los códigos pendientes de los compartimentos
     * vinculados a esa ruta.
     */
    public function updated(Manifest $manifest): void
    {
        $revoke = $manifest->wasChanged(['vehicle_id', 'driver_id'])
            || ($manifest->wasChanged('status') && in_array($manifest->status, self::CLOSED_STATUSES, true));

        if ($revoke) {
            app(AccessCodeService::class)->revokeForManifest($manifest->id);
        }
    }
}
