<?php

// Simulador de posiciones GPS de conductores para el rastreo en vivo.
// Mueve aleatoriamente las ubicaciones cada ~20s. Solo para desarrollo/demo.
// Uso: php simulate-locations.php

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;

$drivers = [35, 47, 48, 56];

$pos = [
    35 => [18.4767, -69.8938],
    47 => [18.5001, -69.9460],
    48 => [18.4621, -69.8957],
    56 => [18.4723, -69.9370],
];

echo "Simulador de ubicaciones iniciado (drivers: ".implode(',', $drivers).")\n";

while (true) {
    foreach ($pos as $id => &$p) {
        // paseo aleatorio ~10-25 m por tick
        $p[0] += (mt_rand(-100, 100) / 10000);
        $p[1] += (mt_rand(-100, 100) / 10000);

        DB::table('driver_locations')->updateOrInsert(
            ['driver_id' => $id],
            [
                'lat' => $p[0],
                'lng' => $p[1],
                'heading' => mt_rand(0, 359),
                'speed' => mt_rand(20, 70) / 10,
                'accuracy' => mt_rand(30, 90),
                'recorded_at' => now(),
                'updated_at' => now(),
            ]
        );
    }
    unset($p);
    echo '['.now()->format('H:i:s')."] posiciones actualizadas\n";
    sleep(20);
}
