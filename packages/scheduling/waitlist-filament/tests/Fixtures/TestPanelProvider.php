<?php

declare(strict_types=1);

namespace Walter\Waitlist\Filament\Tests\Fixtures;

use Filament\Panel;
use Filament\PanelProvider;
use Walter\Waitlist\Filament\WaitlistFilamentPlugin;

final class TestPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->plugin(
                WaitlistFilamentPlugin::make()
                    ->navigationGroup('Agenda')
                    ->currentSiteResolver(static fn (): int => 1),
            );
    }
}
