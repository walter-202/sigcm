<?php

declare(strict_types=1);

namespace App\Filament\Resources\Charges\Pages;

use App\Actions\Cobros\AnularCobro;
use App\Actions\Cobros\RegistrarPagoManual;
use App\Actions\Cobros\VerificarPago;
use App\Filament\Resources\Charges\ChargeResource;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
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
                && $this->canRegisterPayment($record))
            ->authorize(fn (Charge $record): bool => (auth()->user()?->can('Create:Payment') ?? false)
                && $this->canRegisterPayment($record))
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
                    ->directory('comprobantes')
                    // Se valida por extensión (`mimes`) y no por MIME estricto:
                    // un PDF escaneado a veces llega como octet-stream.
                    ->rules(['file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'])
                    ->maxSize(5120)
                    ->required(fn ($get): bool => $get('method') !== PaymentMethod::Cash->value)
                    ->visible(fn ($get): bool => $get('method') !== PaymentMethod::Cash->value),
            ])
            ->action(function (array $data, Charge $record): void {
                try {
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
            ->visible(fn (Charge $record): bool => (auth()->user()?->can('Verify:Payment') ?? false)
                && $this->pendingPayments($record) !== [])
            ->authorize(fn (): bool => auth()->user()?->can('Verify:Payment') ?? false)
            ->form([
                Select::make('payment_id')
                    ->label(__('caja.fields.pending_payment'))
                    ->options(fn (Charge $record): array => $this->pendingPayments($record))
                    // Con un único pago pendiente no se obliga a elegirlo.
                    ->default(fn (Charge $record): ?int => $this->singlePendingPaymentId($record))
                    ->required()
                    ->live()
                    ->helperText(fn ($get): ?string => $this->receiptHint($get('payment_id'))),
                Placeholder::make('receipt_preview')
                    ->label(__('caja.fields.receipt'))
                    ->content(fn ($get): HtmlString => $this->receiptLink($get('payment_id'))),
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
            ->visible(fn (Charge $record): bool => (auth()->user()?->can('Verify:Payment') ?? false)
                && $this->pendingPayments($record) !== [])
            ->authorize(fn (): bool => auth()->user()?->can('Verify:Payment') ?? false)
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
     * ¿El cobro admite un pago nuevo?
     *
     * No si ya está pagado, anulado o con devolución pendiente, ni si hay un
     * pago pendiente de verificar que ya cubre el saldo (cobrar otra vez
     * duplicaría el dinero).
     */
    private function canRegisterPayment(Charge $record): bool
    {
        $refundPending = method_exists($record, 'isRefundPending') && $record->isRefundPending();

        if ($record->isPaid() || $record->isVoided() || $refundPending) {
            return false;
        }

        $pendingCents = (int) $record->payments()
            ->where('status', PaymentStatus::PendingVerification->value)
            ->sum('amount_cents');

        return $pendingCents < $record->balance()->cents;
    }

    /**
     * Texto bajo el selector: referencia y si hay comprobante.
     */
    private function receiptHint(mixed $paymentId): ?string
    {
        if (blank($paymentId)) {
            return null;
        }

        $payment = $this->findPayment((int) $paymentId);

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
        $payment = blank($paymentId) ? null : $this->findPayment((int) $paymentId);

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
     * @return array<int, string>
     */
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
                try {
                    app(AnularCobro::class)->execute($record, (string) $data['reason']);

                    Notification::make()
                        ->title(__('caja.errors.voided_ok'))
                        ->success()
                        ->send();

                    $this->record->refresh();
                } catch (InvalidArgumentException $exception) {
                    Notification::make()
                        ->title($exception->getMessage())
                        ->danger()
                        ->send();

                    $this->halt();
                }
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
            ->modalContent(fn (Charge $record): HtmlString => $this->paymentsList($record));
    }

    /**
     * Tabla de pagos del cobro con enlace al recibo.
     */
    private function paymentsList(Charge $record): HtmlString
    {
        $rows = '';

        foreach ($record->payments()->orderBy('id')->get() as $payment) {
            $canPrint = $payment->status !== PaymentStatus::Rejected;

            // Los estilos van en línea: las clases de Tailwind de una cadena no
            // entran en el build y el enlace salía sin formato (P2).
            $link = $canPrint
                ? sprintf(
                    '<a href="%s" target="_blank" rel="noopener noreferrer" style="color:#0f766e;font-weight:600;text-decoration:underline;">%s</a>',
                    e(self::receiptUrl($payment)),
                    e(__('caja.actions.print_receipt')),
                )
                : e(__('caja.receipt.not_printable'));

            $rows .= sprintf(
                '<tr><td style="padding:.5rem;border-bottom:1px solid #e5e7eb;">#%d</td><td style="padding:.5rem;border-bottom:1px solid #e5e7eb;">%s</td><td style="padding:.5rem;border-bottom:1px solid #e5e7eb;">%s</td><td style="padding:.5rem;border-bottom:1px solid #e5e7eb;">%s</td><td style="padding:.5rem;border-bottom:1px solid #e5e7eb;">%s</td></tr>',
                (int) $payment->getKey(),
                e(__('caja.methods.'.$payment->method->value)),
                e($payment->amount->format()),
                e($payment->status->label()),
                $link,
            );
        }

        return new HtmlString(sprintf(
            '<table style="width:100%%;font-size:.875rem;border-collapse:collapse;"><thead><tr>%s</tr></thead><tbody>%s</tbody></table>',
            '<th style="text-align:left;padding:.5rem;border-bottom:1px solid #d1d5db;">'.e(__('caja.fields.id')).'</th>'
            .'<th style="text-align:left;padding:.5rem;border-bottom:1px solid #d1d5db;">'.e(__('caja.fields.method')).'</th>'
            .'<th style="text-align:left;padding:.5rem;border-bottom:1px solid #d1d5db;">'.e(__('caja.fields.amount')).'</th>'
            .'<th style="text-align:left;padding:.5rem;border-bottom:1px solid #d1d5db;">'.e(__('caja.fields.status')).'</th>'
            .'<th style="text-align:left;padding:.5rem;border-bottom:1px solid #d1d5db;">'.e(__('caja.actions.print_receipt')).'</th>',
            $rows,
        ));
    }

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

    /**
     * Único pago pendiente del cobro, si lo hay: se preselecciona en el modal.
     */
    private function singlePendingPaymentId(Charge $record): ?int
    {
        $pending = $this->pendingPayments($record);

        return count($pending) === 1 ? (int) array_key_first($pending) : null;
    }

    private function findPayment(int $id): ?Payment
    {
        /** @var Charge $charge */
        $charge = $this->getRecord();

        $payment = $charge->payments()->whereKey($id)->first();

        return $payment instanceof Payment ? $payment : null;
    }
}
