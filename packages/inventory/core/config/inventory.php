<?php

declare(strict_types=1);

return [
    'tenant' => [
        'column' => env('INVENTORY_TENANT_COLUMN', 'site_id'),
    ],

    'currency' => env('INVENTORY_CURRENCY', 'BOB'),
    'expiry_warning_days' => (int) env('INVENTORY_EXPIRY_WARNING_DAYS', 30),
];
