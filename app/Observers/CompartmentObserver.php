<?php

namespace App\Observers;

use App\Models\Compartment;
use App\Services\AccessCodeService;

class CompartmentObserver
{
    /**
     * Cambio de unidad o ruta vinculada → los códigos pendientes dejan de ser
     * válidos de inmediato.
     */
    public function updated(Compartment $compartment): void
    {
        if ($compartment->wasChanged(['vehicle_id', 'manifest_id'])) {
            app(AccessCodeService::class)->revokeActive($compartment);
        }
    }
}
