<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Tests\Fixtures;

use BookingSlots\Filament\BookingSlotsPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;

class TestPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->pages([
                Dashboard::class,
            ])
            ->plugin(
                BookingSlotsPlugin::make()
                    ->defaultSlotDuration(30)
                    ->allowedDurations([15, 30, 45])
                    ->timezone('America/La_Paz')
                    ->tenantResolver(static fn (): int => 1)
                    ->schedules()
                    ->holidays()
                    ->serviceDurations(),
            )
            ->middleware([
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
