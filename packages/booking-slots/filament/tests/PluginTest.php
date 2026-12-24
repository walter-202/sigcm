<?php

declare(strict_types=1);

use BookingSlots\Filament\BookingSlotsPlugin;
use BookingSlots\Filament\Resources\ScheduleExceptionResource;
use BookingSlots\Filament\Resources\ScheduleResource;

it('registra el plugin y sus recursos opcionales en el panel', function (): void {
    $plugin = BookingSlotsPlugin::get();

    expect($plugin->getDefaultSlotDuration())->toBe(30)
        ->and($plugin->getAllowedDurations())->toBe([15, 30, 45])
        ->and($plugin->getTimezone())->toBe('America/La_Paz')
        ->and($plugin->resolveTenant())->toBe(1)
        ->and($plugin->getResources())->toContain(ScheduleResource::class, ScheduleExceptionResource::class);
});
