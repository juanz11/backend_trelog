<?php

namespace App\Console\Commands;

use App\Services\AccessCodeService;
use Illuminate\Console\Command;

class ExpireAccessCodes extends Command
{
    protected $signature = 'access-codes:expire';

    protected $description = 'Revoca los códigos de acceso de compartimentos cuya ventana de tiempo ya expiró';

    public function handle(AccessCodeService $codes): int
    {
        $count = $codes->expireOverdue();
        $this->info("Códigos expirados revocados: {$count}");

        return self::SUCCESS;
    }
}
