<?php

use App\Providers\AppServiceProvider;
use App\Providers\AuditServiceProvider;
use App\Providers\ClinicScheduleServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\FilamentDateFormattingServiceProvider;
use App\Providers\SitesServiceProvider;

return [
    AppServiceProvider::class,
    AuditServiceProvider::class,
    ClinicScheduleServiceProvider::class,
    SitesServiceProvider::class,
    FilamentDateFormattingServiceProvider::class,
    AdminPanelProvider::class,
];
