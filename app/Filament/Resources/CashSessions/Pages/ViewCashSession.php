<?php

declare(strict_types=1);

namespace App\Filament\Resources\CashSessions\Pages;

use App\Actions\Cobros\CerrarCaja;
use App\Filament\Resources\CashSessions\CashSessionResource;
use App\Models\CashSession;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Walter\Cobros\Money;

class ViewCashSession extends ViewRecord
{
    protected static string $resource = CashSessionResource::class;

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('cerrarCaja')
                ->label(__('caja.actions.close_session'))
                ->icon(Heroicon::OutlinedStopCircle)
                ->color('warning')
                ->visible(fn (CashSession $record): bool => $record->isOpen())
                ->form([
                    TextInput::make('counted_amount')
                        ->label(__('caja.fields.counted_amount'))
                        ->numeric()
                        ->prefix('Bs')
                        ->step('0.01')
                        ->required(),
                    Textarea::make('notes')
                        ->label(__('caja.fields.notes'))
                        ->maxLength(500)
                        ->helperText(__('caja.errors.difference_reason_required')),
                ])
                ->action(function (CashSession $record, array $data): void {
                    try {
                        app(CerrarCaja::class)->execute(
                            session: $record,
                            counted: Money::ofDecimal((string) $data['counted_amount']),
                            notes: $data['notes'] ?? null,
                            closedBy: Auth::id(),
                        );

                        Notification::make()->title(__('caja.messages.session_closed'))->success()->send();
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                    }
                }),
        ];
    }
}
