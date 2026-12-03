<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Actions;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Livewire;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Throwable;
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
 * El contenido del modal es el componente Livewire {@see QrChargePanel}, que:
 * - muestra el QR y el monto del pago local;
 * - sondea (`wire:poll.3s`) el **estado local** del pago, nunca al banco;
 * - se cierra solo y avisa con un toast cuando el pago pasa a completado;
 * - «Regenerar» anula el QR viejo con anulación estricta y no crea otro si el
 *   banco no confirma la anulación.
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
            // No hay formulario que enviar: todo el contenido es el panel QR.
            ->schema(fn (Charge $record): array => $this->modalSchema($record))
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

    public function startOrFail(Charge $record): Payment
    {
        return app(ChargeFlow::class)->startQr(
            charge: $record,
            driver: QrChargeAvailability::for($record)->driver(),
        );
    }

    /**
     * Esquema del modal: el cobro puede tener ya un pago QR pendiente; si no,
     * se crea al abrirlo.
     *
     * @return array<int, Livewire>
     */
    protected function modalSchema(Charge $record): array
    {
        $payment = $this->pendingPayment($record) ?? $this->start($record);

        if (! $payment instanceof Payment) {
            // Sin pago no hay panel: se muestra la notificación de error que ya
            // emitió `start()`.
            return [];
        }

        return [
            Livewire::make(QrChargePanel::class, ['paymentId' => (int) $payment->getKey()])
                ->key('cobros-qr-panel-'.$payment->getKey()),
        ];
    }

    /**
     * Último pago QR no cerrado del cobro (se reutiliza al reabrir el modal).
     */
    public function pendingPayment(Charge $record): ?Payment
    {
        $payment = $record->payments()
            ->where('method', 'qr')
            ->whereIn('status', ['processing', 'requires_review'])
            ->orderByDesc('id')
            ->first();

        return $payment instanceof Payment ? $payment : null;
    }

    private function notifyError(string $message): void
    {
        Notification::make()->title($message)->danger()->send();
    }
}
