<?php

namespace App\Observers;

use App\Models\Station;
use App\Services\AccessCodeService;

class StationObserver
{
    /**
     * Estación desactivada → revoca los códigos pendientes de todos sus
     * compartimentos.
     */
    public function updated(Station $station): void
    {
        if ($station->wasChanged('active') && ! $station->active) {
            $codes = app(AccessCodeService::class);
            $station->compartments()->each(
                fn ($compartment) => $codes->revokeActive($compartment)
            );
        }
    }
}
