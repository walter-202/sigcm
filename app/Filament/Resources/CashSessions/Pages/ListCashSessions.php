<?php

declare(strict_types=1);

namespace App\Filament\Resources\CashSessions\Pages;

use App\Actions\Cobros\AbrirCaja;
use App\Filament\Resources\CashSessions\CashSessionResource;
use App\Support\Sites\CurrentSite;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Walter\Cobros\Money;

class ListCashSessions extends ListRecords
{
    protected static string $resource = CashSessionResource::class;

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('abrirCaja')
                ->label(__('caja.actions.open_session'))
                ->icon(Heroicon::OutlinedPlayCircle)
                ->modalSubmitActionLabel(__('caja.actions.open_session'))
                ->schema([
                    TextInput::make('opening_amount')
                        ->label(__('caja.fields.opening_amount'))
                        ->numeric()
                        ->prefix('Bs')
                        ->step('0.01')
                        ->minValue(0)
                        ->default(0)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $siteId = app(CurrentSite::class)->resolveId();

                    try {
                        if ($siteId === null) {
                            throw new InvalidArgumentException(__('caja.errors.site_required'));
                        }

                        app(AbrirCaja::class)->execute(
                            userId: (int) Auth::id(),
                            siteId: $siteId,
                            opening: Money::ofDecimal((string) $data['opening_amount']),
                        );

                        Notification::make()->title(__('caja.messages.session_opened'))->success()->send();
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => Auth::user()?->can('Create:CashSession') ?? false),
        ];
    }
}
