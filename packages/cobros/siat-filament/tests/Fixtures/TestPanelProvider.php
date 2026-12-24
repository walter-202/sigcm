<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Filament\Tests\Fixtures;

use Filament\Panel;
use Filament\PanelProvider;
use Walter\Cobros\Siat\Filament\SiatFilamentPlugin;

final class TestPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->plugin(
                SiatFilamentPlugin::make()
                    ->navigationGroup('Facturación')
                    ->siteOptionsResolver(static fn (): array => [1 => 'Sede Central', 2 => 'Sede Norte'])
                    ->currentSiteResolver(static fn (): int => 1),
            );
    }
}
