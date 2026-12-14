<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Actions;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Livewire;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Throwable;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Exceptions\ChargeNotPayable;
use Walter\Cobros\Filament\Livewire\QrChargePanel;
use Walter\Cobros\Filament\Support\Permissions;
use Walter\Cobros\Filament\Support\QrChargeAvailability;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Support\ChargeFlow;

/**
 * Acción «Cobrar con QR», reutilizable desde cualquier pantalla de cobro.
 *
 * Reglas (SIG-COB-50, ronda 1):
 * - **Sin efectos al evaluar el esquema**: el pago se crea o reutiliza una sola
 *   vez al montar la acción (`mountUsing`), y el `paymentId` queda en los
 *   argumentos de la acción montada. Re-renderizar el padre (por ejemplo, al
 *   completarse el pago) ya no puede crear un segundo QR.
 * - `start()` solo corre con `QrChargeAvailability` OK (cobro abierto con saldo,
 *   credencial activa, driver QR real): nunca sobre un cobro pagado.
 * - El contenido del modal es {@see QrChargePanel}, que sondea el **estado
 *   local** del pago y avisa una sola vez al completarse.
 */
class CobrarConQrAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'cobrarConQr';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('cobros-filament::qr.action'))
            ->icon(Heroicon::OutlinedQrCode)
            ->color('primary')
            ->modalHeading(__('cobros-filament::qr.heading'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('cobros-filament::qr.close'))
            ->visible(fn (Charge $record): bool => self::isVisibleFor($record))
            ->authorize(fn (Charge $record): bool => self::isVisibleFor($record))
            ->mountUsing(function (Charge $record, Action $action): void {
                // Único punto con efectos: al abrir el modal se reutiliza el pago
                // pendiente o se crea uno. El resultado queda en los argumentos,
                // así que `schema()` solo lee.
                $payment = $this->pendingPayment($record) ?? $this->start($record);

                $action->arguments([
                    ...$action->getArguments(),
                    'paymentId' => $payment instanceof Payment ? (int) $payment->getKey() : null,
                ]);
            })
            ->schema(fn (Charge $record, Action $action): array => $this->modalSchema($action))
            ->action(fn (): null => null)
            ->extraAttributes(['class' => 'cobros-qr-action']);
    }

    /**
     * Visible solo si el cobro es pagable, su sede tiene credenciales activas y
     * el usuario puede cobrar.
     */
    public static function isVisibleFor(?Charge $record): bool
    {
        if (! $record instanceof Charge) {
            return false;
        }

        if (! Permissions::chargeWithQr(Auth::user())) {
            return false;
        }

        return QrChargeAvailability::for($record)->isAvailable();
    }

    /**
     * Arranca el cobro (crea el pago QR con el driver de la sede).
     */
    public function start(Charge $record): ?Payment
    {
        try {
            return $this->startOrFail($record);
        } catch (ChargeNotPayable $exception) {
            $this->notifyError($exception->getMessage());
        } catch (Throwable $exception) {
            $this->notifyError($exception->getMessage());
        }

        return null;
    }

    /**
     * @throws ChargeNotPayable
     */
    public function startOrFail(Charge $record): Payment
    {
        $availability = QrChargeAvailability::for($record);

        if (! $availability->isAvailable()) {
            throw ChargeNotPayable::because((string) $availability->reason());
        }

        return app(ChargeFlow::class)->startQr(
            charge: $record,
            driver: $availability->driver(),
            reuseOpenQr: true,
        );
    }

    /**
     * Esquema del modal: solo lectura de los argumentos de la acción montada.
     *
     * @return array<int, Livewire>
     */
    protected function modalSchema(Action $action): array
    {
        $paymentId = $action->getArguments()['paymentId'] ?? null;

        if (! is_int($paymentId)) {
            return [];
        }

        return [
            Livewire::make(QrChargePanel::class, ['paymentId' => $paymentId])
                ->key('cobros-qr-panel-'.$paymentId),
        ];
    }

    /**
     * Último pago QR no cerrado del cobro (se reutiliza al reabrir el modal).
     *
     * Nunca devuelve un pago `completed`/`cancelled`: en ese caso hay que crear
     * uno nuevo solo si el cobro sigue pagable (lo decide `start()`).
     */
    public function pendingPayment(Charge $record): ?Payment
    {
        $payment = $record->payments()
            ->where('method', 'qr')
            ->whereIn('status', [
                PaymentStatus::Processing->value,
                PaymentStatus::RequiresReview->value,
            ])
            ->orderByDesc('id')
            ->first();

        return $payment instanceof Payment ? $payment : null;
    }

    private function notifyError(string $message): void
    {
        Notification::make()->title($message)->danger()->send();
    }
}
