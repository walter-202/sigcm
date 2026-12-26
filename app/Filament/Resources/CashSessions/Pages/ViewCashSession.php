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
                ->visible(fn (CashSession $record): bool => $record->isOpen()
                    && (auth()->user()?->can('update', $record) ?? false))
                ->authorize(fn (CashSession $record): bool => auth()->user()?->can('update', $record) ?? false)
                ->stickyModalFooter()
                ->modalSubmitActionLabel(__('caja.actions.close_session'))
                ->schema([
                    TextInput::make('counted_amount')
                        ->label(__('caja.fields.counted_amount'))
                        ->numeric()
                        ->prefix('Bs')
                        ->step('0.01')
                        ->minValue(0)
                        ->live(onBlur: true)
                        ->helperText(function (CashSession $record, mixed $state): ?string {
                            if (! is_numeric($state) || (float) $state < 0) {
                                return null;
                            }

                            $difference = (int) round(((float) $state) * 100) - $record->expectedCashCents();

                            return __('caja.fields.counted_preview', [
                                'amount' => number_format($difference / 100, 2, ',', '.'),
                            ]);
                        })
                        ->afterStateUpdated(function (TextInput $component): void {
                            // La diferencia se vuelve a validar al enviar el conteo corregido.
                            $this->resetValidation($component->getContainer()->getStatePath().'.notes');
                        })
                        ->required(),
                    Textarea::make('notes')
                        ->label(__('caja.fields.notes'))
                        ->maxLength(500)
                        ->required(function (CashSession $record, $get): bool {
                            // Si el conteo no cuadra con el esperado, el motivo es
                            // obligatorio: se valida en el propio formulario.
                            $counted = $get('counted_amount');

                            if ($counted === null || $counted === '') {
                                return false;
                            }

                            $difference = (int) round(((float) $counted) * 100) - $record->expectedCashCents();

                            return $difference !== 0;
                        })
                        ->validationMessages([
                            'required' => __('caja.errors.difference_reason_required'),
                        ]),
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

                        // La ficha debe mostrar «Cerrada» y ocultar el botón sin
                        // recargar a mano.
                        $this->redirect(static::getResource()::getUrl('view', ['record' => $record]), navigate: false);
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                    }
                }),
        ];
    }
}
