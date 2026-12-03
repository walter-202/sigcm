<?php

declare(strict_types=1);

namespace App\Filament\Resources\Charges\Pages;

use App\Actions\Cobros\RegistrarPagoManual;
use App\Actions\Cobros\VerificarPago;
use App\Filament\Resources\Charges\ChargeResource;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Throwable;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Money;

/**
 * Ficha del cobro con las acciones de pago manual y verificación (#39).
 *
 * El botón «Cobrar con QR» queda pendiente hasta que el carril Baneco publique
 * el driver: aquí no se muestra para no ofrecer un cobro que fallaría.
 */
class ViewCharge extends ViewRecord
{
    protected static string $resource = ChargeResource::class;

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->registrarPagoAction(),
            $this->verificarPagoAction(),
            $this->rechazarPagoAction(),
        ];
    }

    private function registrarPagoAction(): Action
    {
        return Action::make('registrarPago')
            ->label(__('caja.actions.register_payment'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->form([
                Select::make('method')
                    ->label(__('caja.fields.method'))
                    ->options([
                        PaymentMethod::Cash->value => __('caja.methods.cash'),
                        PaymentMethod::Transfer->value => __('caja.methods.transfer'),
                        PaymentMethod::Card->value => __('caja.methods.card'),
                        PaymentMethod::Other->value => __('caja.methods.voucher'),
                    ])
                    ->default(PaymentMethod::Cash->value)
                    ->required()
                    ->live(),
                TextInput::make('amount')
                    ->label(__('caja.fields.amount'))
                    ->numeric()
                    ->prefix('Bs')
                    ->step('0.01')
                    ->required(),
                TextInput::make('reference')
                    ->label(__('caja.fields.reference'))
                    ->maxLength(120)
                    ->visible(fn ($get): bool => $get('method') !== PaymentMethod::Cash->value)
                    ->required(fn ($get): bool => $get('method') !== PaymentMethod::Cash->value),
                FileUpload::make('receipt_path')
                    ->label(__('caja.fields.receipt'))
                    ->disk('local')
                    ->directory('comprobantes')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])
                    ->maxSize(5120)
                    ->visible(fn ($get): bool => $get('method') !== PaymentMethod::Cash->value),
            ])
            ->action(function (array $data, Charge $record): void {
                try {
                    app(RegistrarPagoManual::class)->execute(
                        charge: $record,
                        amount: Money::ofDecimal((string) $data['amount']),
                        method: PaymentMethod::from((string) $data['method']),
                        reference: $data['reference'] ?? null,
                        receiptPath: $data['receipt_path'] ?? null,
                    );

                    Notification::make()
                        ->title(__('caja.messages.payment_registered'))
                        ->success()
                        ->send();
                } catch (InvalidArgumentException $exception) {
                    Notification::make()
                        ->title($exception->getMessage())
                        ->danger()
                        ->send();

                    $this->halt();
                }
            });
    }

    private function verificarPagoAction(): Action
    {
        return Action::make('verificarPago')
            ->label(__('caja.actions.verify_payment'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->form([
                Select::make('payment_id')
                    ->label(__('caja.fields.pending_payment'))
                    ->options(fn (Charge $record): array => $this->pendingPayments($record))
                    ->required(),
            ])
            ->action(function (array $data): void {
                $payment = $this->findPayment((int) $data['payment_id']);

                if (! $payment instanceof Payment) {
                    return;
                }

                try {
                    app(VerificarPago::class)->approve($payment, Auth::id());

                    Notification::make()->title(__('caja.messages.payment_verified'))->success()->send();
                } catch (Throwable $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $this->halt();
                }
            });
    }

    private function rechazarPagoAction(): Action
    {
        return Action::make('rechazarPago')
            ->label(__('caja.actions.reject_payment'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->form([
                Select::make('payment_id')
                    ->label(__('caja.fields.pending_payment'))
                    ->options(fn (Charge $record): array => $this->pendingPayments($record))
                    ->required(),
                Textarea::make('reason')
                    ->label(__('caja.fields.rejection_reason'))
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (array $data): void {
                $payment = $this->findPayment((int) $data['payment_id']);

                if (! $payment instanceof Payment) {
                    return;
                }

                try {
                    app(VerificarPago::class)->reject($payment, (string) $data['reason'], Auth::id());

                    Notification::make()->title(__('caja.messages.payment_rejected'))->warning()->send();
                } catch (Throwable $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $this->halt();
                }
            });
    }

    /**
     * @return array<int, string>
     */
    private function pendingPayments(Charge $record): array
    {
        return $record->payments()
            ->where('status', 'pending_verification')
            ->get()
            ->mapWithKeys(fn (Payment $payment): array => [
                $payment->id => '#'.$payment->id.' · '.$payment->amount->format().' · '.(string) $payment->getAttribute('reference'),
            ])
            ->all();
    }

    private function findPayment(int $id): ?Payment
    {
        /** @var Charge $charge */
        $charge = $this->getRecord();

        $payment = $charge->payments()->whereKey($id)->first();

        return $payment instanceof Payment ? $payment : null;
    }
}
