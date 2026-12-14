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
        $user = auth()->user();
        $requested = blank($value) ? null : (int) $value;
        $currentSite = app(CurrentSite::class);

        if ($requested === null) {
            if ($user === null || ! $user->hasRole('super_admin')) {
                $this->siteId = $currentSite->resolveId($user);

                return;
            }

            $this->siteId = null;
            $currentSite->set(null);
            $this->redirect(request()->header('Referer') ?? '/admin');

            return;
        }

        $allowedIds = $currentSite->availableFor($user)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        if (! in_array($requested, $allowedIds, true)) {
            $this->siteId = $currentSite->resolveId($user);

            return;
        }

        $this->siteId = $requested;
        $currentSite->set($requested);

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
