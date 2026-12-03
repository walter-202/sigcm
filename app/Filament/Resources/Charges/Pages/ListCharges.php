<?php

declare(strict_types=1);

namespace App\Filament\Resources\Charges\Pages;

use App\Filament\Resources\Charges\ChargeResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

/**
 * Listado de cobros con la pestaña «Por verificar».
 *
 * Quien verifica transferencias no debería cazarlas por el filtro de estado del
 * cobro: el pago pendiente vive en otra tabla. La pestaña deja esas filas a un
 * clic, y el contador del menú avisa que hay trabajo.
 */
class ListCharges extends ListRecords
{
    protected static string $resource = ChargeResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $tabs = [
            'todos' => Tab::make(__('caja.charges.tabs.all')),
        ];

        if (auth()->user()?->can('Verify:Payment') ?? false) {
            $tabs['por_verificar'] = Tab::make(__('caja.charges.tabs.pending'))
                ->icon('heroicon-o-banknotes')
                ->badge(fn (): ?string => $this->pendingBadge())
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereHas(
                    'payments',
                    fn (Builder $payments): Builder => $payments->where('status', 'pending_verification'),
                ));
        }

        return $tabs;
    }

    /**
     * Número de cobros del alcance del usuario con un pago por verificar.
     */
    private function pendingBadge(): ?string
    {
        $count = ChargeResource::pendingVerificationQuery()->count();

        return $count > 0 ? (string) $count : null;
    }
}
