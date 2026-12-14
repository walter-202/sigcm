<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament;

use Filament\Panel;
use Illuminate\Support\ServiceProvider;

/**
 * Provider del paquete de pantallas de cobros.
 *
 * Registra el {@see CobrosPlugin} **sin tocar** `AdminPanelProvider`: cada vez
 * que Filament construye un panel, se le añade el plugin. El plugin solo aporta
 * pantallas (avisos recibidos y credenciales) y no reordena ni reemplaza nada
 * del panel anfitrión.
 *
 * Desactivación: `COBROS_FILAMENT_ENABLED=false` en el entorno (por ejemplo en
 * una suite que no quiera estas rutas).
 */
final class CobrosFilamentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cobros-filament.php', 'cobros-filament');

        $this->loadViewsFrom(__DIR__.'/../resources/views', 'cobros-filament');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'cobros-filament');
    }

    public function boot(): void
    {
        if (! (bool) config('cobros-filament.enabled', true)) {
            return;
        }

        Panel::configureUsing(function (Panel $panel): void {
            $panelId = $panel->getId();

            if ($panelId !== (string) config('cobros-filament.panel', 'admin')) {
                return;
            }

            if ($panel->hasPlugin('filament-cobros')) {
                return;
            }

            $panel->plugin(CobrosPlugin::make());
        });
    }
}
