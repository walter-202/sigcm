<?php

declare(strict_types=1);

namespace App\Filament\Resources\Charges\Pages;

use App\Actions\Cobros\AnularCobro;
use App\Actions\Cobros\RegistrarPagoManual;
use App\Actions\Cobros\VerificarPago;
use App\Filament\Resources\Charges\ChargeResource;
use App\Queries\CobroPagosQuery;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\On;
use Throwable;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Filament\Actions\CobrarConQrAction;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Money;

/**
 * Ficha del cobro con las acciones de pago manual y verificación (#39).
 *
 * «Cobrar con QR» viene del paquete `walter-202/filament-cobros` y solo se pinta
 * si el cobro es pagable, la sede tiene credenciales activas del banco y el
 * usuario puede cobrar (ver `CobrarConQrAction::isVisibleFor`).
 */
class ViewCharge extends ViewRecord
{
    protected static string $resource = ChargeResource::class;

    /**
     * Título legible en vez del ULID crudo.
     */
    public function getTitle(): string
    {
        $record = $this->getRecord();

        return $record instanceof Charge
            ? trim($record->concept.' · '.$record->amount->format())
            : (string) __('caja.charges.title');
    }

    /**
     * El panel QR avisa cuando el pago local pasa a completado: se cierra el
     * modal de la acción y se refresca la ficha (el toast lo emite el panel,
     * una sola vez).
     */
    #[On('cobros-qr-completed')]
    public function cerrarCobroQr(int $paymentId): void
    {
        if ($this->getMountedAction()?->getName() === 'cobrarConQr') {
            $this->unmountAction();
        }

        $this->record->refresh();
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            CobrarConQrAction::make(),
            $this->anularCobroAction(),
            $this->registrarPagoAction(),
            $this->paymentsAction(),
            $this->verificarPagoAction(),
            $this->rechazarPagoAction(),
        ];
    }

    private function registrarPagoAction(): Action
    {
        return Action::make('registrarPago')
            ->label(__('caja.actions.register_payment'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->visible(fn (Charge $record): bool => (auth()->user()?->can('Create:Payment') ?? false)
                && $this->paymentsQuery()->canRegisterPayment($record))
            ->authorize(fn (Charge $record): bool => (auth()->user()?->can('Create:Payment') ?? false)
                && $this->paymentsQuery()->canRegisterPayment($record))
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
                    ->minValue(0.01)
                    ->maxValue(fn (Charge $record): float => $record->balance()->cents / 100)
                    ->helperText(fn (Charge $record): string => __('caja.messages.balance_help', [
                        'balance' => $record->balance()->format(),
                    ]))
                    ->required(),
                TextInput::make('reference')
                    ->label(__('caja.fields.reference'))
                    ->maxLength(120)
                    ->visible(fn ($get): bool => $get('method') !== PaymentMethod::Cash->value)
                    ->required(fn ($get): bool => $get('method') !== PaymentMethod::Cash->value),
                FileUpload::make('receipt_path')
                    ->label(__('caja.fields.receipt'))
                    ->disk('local')
                    ->visibility('private')
                    ->directory('comprobantes')
                    // Se valida por extensión (`mimes`) y no por MIME estricto:
                    // un PDF escaneado a veces llega como octet-stream.
                    ->rules(['file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'])
                    ->maxSize(5120)
                    ->required(fn ($get): bool => $get('method') !== PaymentMethod::Cash->value)
                    ->visible(fn ($get): bool => $get('method') !== PaymentMethod::Cash->value),
            ])
            ->action(function (array $data, Charge $record): void {
                $this->runChargeAction(function () use ($data, $record): void {
                    $payment = app(RegistrarPagoManual::class)->execute(
                        charge: $record,
                        amount: Money::ofDecimal((string) $data['amount']),
                        method: PaymentMethod::from((string) $data['method']),
                        reference: $data['reference'] ?? null,
                        receiptPath: $this->normalizeReceipt($data['receipt_path'] ?? null),
                    );

                    Notification::make()
                        ->title(__('caja.messages.payment_registered'))
                        ->success()
                        ->actions([
                            Action::make('imprimirRecibo')
                                ->label(__('caja.actions.print_receipt'))
                                ->icon(Heroicon::OutlinedPrinter)
                                ->url(self::receiptUrl($payment), shouldOpenInNewTab: true),
                        ])
                        ->send();

                    $this->record->refresh();
                });
            });
    }

    private function verificarPagoAction(): Action
    {
        return Action::make('verificarPago')
            ->label(__('caja.actions.verify_payment'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (Charge $record): bool => (auth()->user()?->can('Verify:Payment') ?? false)
                && $this->paymentsQuery()->pendingOptions($record) !== [])
            ->authorize(fn (): bool => auth()->user()?->can('Verify:Payment') ?? false)
            ->form([
                Select::make('payment_id')
                    ->label(__('caja.fields.pending_payment'))
                    ->options(fn (Charge $record): array => $this->paymentsQuery()->pendingOptions($record))
                    // Con un único pago pendiente no se obliga a elegirlo.
                    ->default(fn (Charge $record): ?int => $this->paymentsQuery()->singlePendingPaymentId($record))
                    ->required()
                    ->live()
                    ->helperText(fn ($get): ?string => $this->receiptHint($get('payment_id'))),
                Placeholder::make('receipt_preview')
                    ->label(__('caja.fields.receipt'))
                    ->content(fn ($get): HtmlString => $this->receiptLink($get('payment_id'))),
            ])
            ->action(function (array $data, Charge $record): void {
                $payment = $this->paymentsQuery()->findForCharge($record, (int) $data['payment_id']);

                if (! $payment instanceof Payment) {
                    return;
                }

                $this->runChargeAction(function () use ($payment): void {
                    $result = app(VerificarPago::class)->approve($payment, Auth::id());
                    if ($result->status === PaymentStatus::RequiresReview) {
                        Notification::make()->title(__('caja.messages.payment_requires_review'))->warning()->send();

                        return;
                    }

                    Notification::make()->title(__('caja.messages.payment_verified'))->success()->send();
                });
            });
    }

    private function rechazarPagoAction(): Action
    {
        return Action::make('rechazarPago')
            ->label(__('caja.actions.reject_payment'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Charge $record): bool => (auth()->user()?->can('Verify:Payment') ?? false)
                && $this->paymentsQuery()->pendingOptions($record) !== [])
            ->authorize(fn (): bool => auth()->user()?->can('Verify:Payment') ?? false)
            ->form([
                Select::make('payment_id')
                    ->label(__('caja.fields.pending_payment'))
                    ->options(fn (Charge $record): array => $this->paymentsQuery()->pendingOptions($record))
                    ->required(),
                Textarea::make('reason')
                    ->label(__('caja.fields.rejection_reason'))
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (array $data, Charge $record): void {
                $payment = $this->paymentsQuery()->findForCharge($record, (int) $data['payment_id']);

                if (! $payment instanceof Payment) {
                    return;
                }

                $this->runChargeAction(function () use ($payment, $data): void {
                    app(VerificarPago::class)->reject($payment, (string) $data['reason'], Auth::id());
                    Notification::make()->title(__('caja.messages.payment_rejected'))->warning()->send();
                });
            });
    }

    /**
     * `FileUpload` entrega el archivo como arreglo con una ruta relativa.
     */
    private function normalizeReceipt(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = reset($value) ?: null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Texto bajo el selector: referencia y si hay comprobante.
     */
    private function receiptHint(mixed $paymentId): ?string
    {
        $payment = $this->findPayment($paymentId);

        if (! $payment instanceof Payment) {
            return null;
        }

        return $payment->hasReceipt()
            ? __('caja.messages.receipt_attached', ['reference' => (string) $payment->getAttribute('reference')])
            : __('caja.errors.receipt_missing');
    }

    /**
     * Vista previa del comprobante dentro del modal de verificación.
     *
     * Imágenes y PDF se muestran embebidos: quien verifica no debería tener que
     * abrir otra pestaña para comprobar el importe y el sello del banco.
     */
    private function receiptLink(mixed $paymentId): HtmlString
    {
        $payment = $this->findPayment($paymentId);

        if (! $payment instanceof Payment || ! $payment->hasReceipt()) {
            return new HtmlString('<span class="text-sm text-gray-500">—</span>');
        }

        $url = route('sigcm.cobros.receipt', ['payment' => $payment->getKey()]);
        $extension = strtolower(pathinfo((string) $payment->getAttribute('receipt_path'), PATHINFO_EXTENSION));

        $preview = in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)
            ? sprintf('<img src="%s" alt="%s" class="mt-2 max-h-96 w-auto rounded border border-gray-200" />', e($url), e(__('caja.fields.receipt')))
            : sprintf(
                '<iframe src="%s" title="%s" class="mt-2 h-96 w-full rounded border border-gray-200"></iframe>',
                e($url),
                e(__('caja.fields.receipt')),
            );

        return new HtmlString(sprintf(
            '<div><a href="%s" target="_blank" rel="noopener noreferrer" class="text-sm font-medium text-primary-600 underline">%s</a>%s</div>',
            e($url),
            e(__('caja.actions.open_receipt')),
            $preview,
        ));
    }

    /**
     * «Anular cobro» (F6): solo para cobros abiertos sin pagos. Pide motivo y
     * confirmación; deja estado, fecha y motivo en el propio cobro.
     */
    private function anularCobroAction(): Action
    {
        return Action::make('anularCobro')
            ->label(__('caja.actions.void_charge'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('caja.actions.void_charge'))
            ->modalDescription(__('caja.actions.void_charge_confirm'))
            ->visible(fn (Charge $record): bool => (auth()->user()?->can('Update:Charge') ?? false)
                && $record->status === ChargeState::Open
                && ! $record->payments()->exists())
            ->authorize(fn (Charge $record): bool => (auth()->user()?->can('Update:Charge') ?? false)
                && $record->status === ChargeState::Open)
            ->schema([
                Textarea::make('reason')
                    ->label(__('caja.fields.rejection_reason'))
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (array $data, Charge $record): void {
                $this->runChargeAction(function () use ($data, $record): void {
                    app(AnularCobro::class)->execute($record, (string) $data['reason']);
                    Notification::make()->title(__('caja.errors.voided_ok'))->success()->send();
                    $this->record->refresh();
                });
            });
    }

    /**
     * URL del recibo imprimible de un pago (P0-B).
     */
    public static function receiptUrl(Payment $payment): string
    {
        return route('sigcm.cobros.payment_receipt', ['payment' => $payment->getKey()]);
    }

    /**
     * Pagos del cobro, con su botón de recibo (P0-B). Un pago rechazado no se
     * imprime; uno pendiente de verificación sí (la vista lo marca).
     */
    private function paymentsAction(): Action
    {
        return Action::make('verPagos')
            ->label(__('caja.actions.view_payments'))
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('gray')
            ->modalHeading(__('caja.actions.view_payments'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('caja.actions.close'))
            ->visible(fn (Charge $record): bool => $record->payments()->exists())
            ->modalContent(fn (Charge $record): View => view('filament.components.charge-payments-modal', [
                'payments' => $this->paymentsQuery()->orderedPayments($record),
            ]));
    }

    /**
     * @param  callable(): void  $callback
     */
    private function runChargeAction(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();

            $this->halt();
        }
    }

    private function paymentsQuery(): CobroPagosQuery
    {
        return app(CobroPagosQuery::class);
    }

    private function findPayment(mixed $id): ?Payment
    {
        $record = $this->getRecord();

        if (blank($id) || ! $record instanceof Charge) {
            return null;
        }

        return $this->paymentsQuery()->findForCharge($record, (int) $id);
    }
}
