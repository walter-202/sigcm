<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Driver por defecto
    |--------------------------------------------------------------------------
    |
    | `fake` existe siempre y sirve para pruebas y entornos locales. Los drivers
    | reales (Baneco, BCP, BISA) se registran desde su propio paquete.
    |
    */

    'default' => env('COBROS_DRIVER', 'fake'),

    /*
    |--------------------------------------------------------------------------
    | Tenant
    |--------------------------------------------------------------------------
    |
    | Columna que segmenta los datos por sede y el resolutor del tenant actual.
    | En sigcm la columna es `site_id` y el resolutor apunta a `CurrentSite`;
    | el paquete no conoce esos nombres.
    |
    */

    'tenant' => [
        'column' => env('COBROS_TENANT_COLUMN', 'site_id'),
        'resolver' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | QR
    |--------------------------------------------------------------------------
    |
    | Tiempo de vida del QR en segundos (15 minutos por defecto). El vencimiento
    | local solo dispara anulación + reconsulta: nunca rechaza un pago.
    |
    */

    'qr' => [
        'ttl_seconds' => (int) env('COBROS_QR_TTL_SECONDS', 900),
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhooks
    |--------------------------------------------------------------------------
    */

    'webhooks' => [
        'prefix' => env('COBROS_WEBHOOK_PREFIX', 'cobros/webhooks'),
        'middleware' => ['api'],
        'tolerance_seconds' => (int) env('COBROS_WEBHOOK_TOLERANCE', 300),
        'allowed_ips' => [],
        'throttle' => [
            'max_attempts' => (int) env('COBROS_WEBHOOK_THROTTLE', 120),
            'decay_seconds' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Polling
    |--------------------------------------------------------------------------
    */

    'polling' => [
        'backoff_minutes' => [1, 2, 5, 10],
        'batch_size' => (int) env('COBROS_POLL_BATCH', 50),
        'max_per_run' => (int) env('COBROS_POLL_MAX', 500),
        'max_attempts' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Programación
    |--------------------------------------------------------------------------
    |
    | `cobros:poll` se registra cada minuto con `withoutOverlapping()`. La app
    | puede apagarlo si ya lo corre por su cuenta.
    |
    */

    'schedule' => [
        'poll_enabled' => (bool) env('COBROS_SCHEDULE_POLL', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Throttle de llamadas salientes
    |--------------------------------------------------------------------------
    |
    | Protege al banco (y a nosotros) de ráfagas. Se cuenta por driver + tenant,
    | nunca por IP.
    |
    */

    'rate_limit' => [
        'max_attempts' => (int) env('COBROS_RATE_LIMIT', 60),
        'decay_seconds' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Credenciales
    |--------------------------------------------------------------------------
    */

    'credentials' => [
        'cache_ttl_seconds' => (int) env('COBROS_CREDENTIALS_TTL', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Logs
    |--------------------------------------------------------------------------
    */

    'log_channel' => env('COBROS_LOG_CHANNEL'),
];
