<?php

use App\Providers\AppServiceProvider;
use App\Providers\AuditServiceProvider;
use App\Providers\ClinicScheduleServiceProvider;
use App\Providers\CobrosAppServiceProvider;
use App\Providers\CobrosServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\FilamentDateFormattingServiceProvider;
use App\Providers\SitesServiceProvider;

return [
    AppServiceProvider::class,
    AuditServiceProvider::class,
    ClinicScheduleServiceProvider::class,
    CobrosServiceProvider::class,
    CobrosAppServiceProvider::class,
    SitesServiceProvider::class,
    FilamentDateFormattingServiceProvider::class,
    AdminPanelProvider::class,
];
