<?php

use App\Providers\AppServiceProvider;
use App\Providers\AuditServiceProvider;
use App\Providers\ClinicScheduleServiceProvider;
use App\Providers\Filament\AdminPanelProvider;

return [
    AppServiceProvider::class,
    AuditServiceProvider::class,
    ClinicScheduleServiceProvider::class,
    AdminPanelProvider::class,
];
