<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Support\Sites\CurrentSite;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Selector de «sede actual» en la barra superior (#36).
 *
 * `super_admin` puede elegir «Todas las sedes» (sin filtro); el resto solo ve
 * las sedes que tiene asignadas. El cambio se guarda en sesión y recarga para
 * que los scopes de las tablas y widgets se apliquen de inmediato.
 */
class SiteSwitcher extends Component
{
    public ?int $siteId = null;

    public function mount(): void
    {
        $this->siteId = app(CurrentSite::class)->id();
    }

    public function updatedSiteId(mixed $value): void
    {
        $this->siteId = blank($value) ? null : (int) $value;

        app(CurrentSite::class)->set($this->siteId);

        $this->redirect(request()->header('Referer') ?? '/admin');
    }

    public function render(): View
    {
        return view('filament.components.site-switcher', [
            'sites' => app(CurrentSite::class)->availableFor(auth()->user()),
            'canSeeAll' => (bool) auth()->user()?->hasRole('super_admin'),
            'current' => $this->siteId,
        ]);
    }
}
