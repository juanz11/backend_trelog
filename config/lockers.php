<?php

return [
    /*
     * Adaptador del fabricante de lockers. 'null' = sin hardware (no-op,
     * solo log). 'http' = API REST genérica — cuando se defina la marca
     * del locker, basta crear otro adapter que implemente LockerGateway.
     */
    'driver' => env('LOCKER_DRIVER', 'null'),

    'http' => [
        'base_url' => env('LOCKER_API_URL'),
        'token' => env('LOCKER_API_TOKEN'),
        'timeout' => (int) env('LOCKER_API_TIMEOUT', 8),
    ],

    // Secreto compartido para autenticar los webhooks entrantes del hardware.
    'webhook_secret' => env('LOCKER_WEBHOOK_SECRET'),

    // Minutos sin heartbeat antes de declarar la estación desconectada.
    'heartbeat_ttl' => (int) env('LOCKER_HEARTBEAT_TTL', 5),
];
