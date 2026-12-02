<?php

use App\Providers\AppServiceProvider;
use App\Providers\AuditServiceProvider;
use App\Providers\ClinicScheduleServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\FilamentDateFormattingServiceProvider;

return [
    AppServiceProvider::class,
    AuditServiceProvider::class,
    ClinicScheduleServiceProvider::class,
    FilamentDateFormattingServiceProvider::class,
    AdminPanelProvider::class,
];
