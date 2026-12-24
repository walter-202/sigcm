<?php

declare(strict_types=1);

namespace Walter\Inventory\Filament\Tests\Fixtures;

use Filament\Panel;
use Filament\PanelProvider;
use Walter\Inventory\Filament\InventoryFilamentPlugin;

final class TestPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->plugin(
                InventoryFilamentPlugin::make()
                    ->navigationGroup('Farmacia')
                    ->currentSiteResolver(static fn (): int => 1),
            );
    }
}
