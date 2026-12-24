<?php

declare(strict_types=1);

return [
    'default_base_url' => env('COBROS_SIAT_BASE_URL', 'https://pilotosiatservicios.impuestos.gob.bo/v2'),
    'default_environment' => env('COBROS_SIAT_ENVIRONMENT', 'pilot'),
    'timezone' => env('COBROS_SIAT_TIMEZONE', 'America/La_Paz'),

    'http' => [
        'timeout' => (int) env('COBROS_SIAT_TIMEOUT', 12),
        'connect_timeout' => (int) env('COBROS_SIAT_CONNECT_TIMEOUT', 3),
    ],

    'storage' => [
        'disk' => env('COBROS_SIAT_DISK', 'local'),
        'prefix' => env('COBROS_SIAT_XML_PREFIX', 'siat-invoices'),
    ],

    'queue' => [
        'connection' => env('COBROS_SIAT_QUEUE_CONNECTION'),
        'queue' => env('COBROS_SIAT_QUEUE', 'default'),
        'tries' => (int) env('COBROS_SIAT_JOB_TRIES', 3),
        'backoff' => [30, 120, 300],
    ],
];
