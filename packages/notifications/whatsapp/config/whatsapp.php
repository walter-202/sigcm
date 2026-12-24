<?php

declare(strict_types=1);

return [
    'graph_base_url' => env('WHATSAPP_GRAPH_BASE_URL', 'https://graph.facebook.com'),
    'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v21.0'),
    'default_country_code' => env('WHATSAPP_DEFAULT_COUNTRY_CODE', '591'),

    'http' => [
        'timeout' => (int) env('WHATSAPP_TIMEOUT', 8),
        'connect_timeout' => (int) env('WHATSAPP_CONNECT_TIMEOUT', 3),
    ],

    'tenant' => [
        'column' => env('WHATSAPP_TENANT_COLUMN', 'site_id'),
    ],

    'fallback' => [
        'allow_env' => (bool) env('WHATSAPP_ALLOW_ENV_FALLBACK', false),
        'token' => env('WHATSAPP_ACCESS_TOKEN', ''),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID', ''),
        'template_name' => env('WHATSAPP_DEFAULT_TEMPLATE_NAME'),
        'template_language' => env('WHATSAPP_DEFAULT_TEMPLATE_LANGUAGE', 'es'),
    ],
];
