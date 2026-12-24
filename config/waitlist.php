<?php

declare(strict_types=1);

return [
    'tenant' => ['column' => 'site_id'],
    'schedule' => ['enabled' => env('WAITLIST_SCHEDULE_ENABLED', true)],
];
