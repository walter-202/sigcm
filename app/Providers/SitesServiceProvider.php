<?php

declare(strict_types=1);

namespace App\Providers;

use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

/**
 * Registra el selector de «sede actual» en la barra superior del panel (#36).
 *
 * Vive en su propio provider porque `AdminPanelProvider` pertenece a otro carril.
 * El render hook es la vía de Filament 5 para añadir UI al panel sin tocar la
 * configuración del mismo.
 */
final class SitesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        FilamentView::registerRenderHook(
            PanelsRenderHook::TOPBAR_END,
            fn (): string => Blade::render(
                '<livewire:site-switcher />'
            ),
        );
    }
}
