<?php

declare(strict_types=1);

// Valores por defecto; cada panel puede sobrescribirlos con BookingSlotsPlugin::make()->...
return [
    'default_slot_duration' => 30,
    'allowed_durations' => [15, 20, 30, 45, 60],
    'timezone' => env('SCHEDULING_TIMEZONE', 'UTC'),
    'min_lead_minutes' => 0,
    'next_available' => ['limit' => 3, 'max_days' => 14],
];
