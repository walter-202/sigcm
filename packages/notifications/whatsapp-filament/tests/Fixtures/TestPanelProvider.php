<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Filament\Tests\Fixtures;

use Filament\Panel;
use Filament\PanelProvider;
use Walter\WhatsApp\Filament\WhatsAppFilamentPlugin;

final class TestPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->plugin(
                WhatsAppFilamentPlugin::make()
                    ->navigationGroup('Notificaciones')
                    ->siteOptionsResolver(static fn (): array => [1 => 'Sede Central'])
                    ->currentSiteResolver(static fn (): int => 1),
            );
    }
}
