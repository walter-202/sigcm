<?php

declare(strict_types=1);

return [
    'tenant' => [
        'column' => env('WAITLIST_TENANT_COLUMN', 'site_id'),
    ],

    'offer_ttl_minutes' => (int) env('WAITLIST_OFFER_TTL_MINUTES', 15),
    'timezone' => env('WAITLIST_TIMEZONE', 'America/La_Paz'),

    'schedule' => [
        'enabled' => (bool) env('WAITLIST_SCHEDULE_ENABLED', false),
    ],
];
