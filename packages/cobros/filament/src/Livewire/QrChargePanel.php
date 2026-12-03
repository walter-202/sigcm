<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Livewire;

use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Throwable;
use Walter\Cobros\Contracts\CancelsQrCharges;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Exceptions\CancelNotConfirmed;
use Walter\Cobros\Exceptions\CobrosException;
use Walter\Cobros\Exceptions\ReconsultNeedsReview;
use Walter\Cobros\Facades\Cobros;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Support\ChargeFlow;

/**
 * Contenido del modal «Cobrar con QR».
 *
 * Es un componente Livewire aparte para que `wire:poll.3s` refresque **solo**
 * este panel: consulta el estado local del pago (la base), nunca al banco.
 * Cuando el pago está completado, emite `cobros-qr-completed` para que la acción
 * lo cierre y muestre el toast una sola vez.
 */
class QrChargePanel extends Component
{
    public int $paymentId;

    public string $amount = '';

    public ?string $qrImageUrl = null;

    public ?string $qrPayload = null;

    public ?string $expiresAt = null;

    public ?string $status = null;

    public bool $completed = false;

    public bool $canRegenerate = false;

    /**
     * @param  array<string, mixed>  $payment
     */
    public function mount(int $paymentId): void
    {
        $this->paymentId = $paymentId;
        $this->hydrateFromPayment();
        // El estado inicial del panel no cuenta como transición: si el pago ya
        // estaba completado al abrir, no hay toast ni cierre automático.
        $this->completed = false;
    }

    public function render(): View
    {
        return view('cobros-filament::qr.panel');
    }

    /**
     * Sondeo del estado **local** del pago.
     */
    public function refreshPaymentStatus(): void
    {
        $payment = $this->payment();

        if (! $payment instanceof Payment) {
            return;
        }

        $wasCompleted = $this->completed;

        $this->hydrateFromPayment($payment);

        if ($payment->isCompleted() && ! $wasCompleted) {
            $this->completed = true;

            // Un solo aviso por pago: lo emite este componente, que es el que
            // detecta el cambio de estado en la base.
            Notification::make()
                ->title(__('cobros-filament::qr.messages.completed'))
                ->body($payment->amount->format())
                ->success()
                ->send();

            // La acción de la página escucha el evento y desmonta el modal.
            $this->dispatch('cobros-qr-completed', paymentId: $this->paymentId);
        }
    }

    public function regenerate(): void
    {
        $payment = $this->payment();
        $charge = $payment?->charge;

        if (! $payment instanceof Payment || ! $charge instanceof Charge) {
            return;
        }

        try {
            app(ChargeFlow::class)->regenerate($charge, $payment);
        } catch (CancelNotConfirmed) {
            // No se crea un segundo QR: el viejo podría seguir cobrable.
            $this->notifyError(__('cobros-filament::qr.messages.cancel_not_confirmed'));

            return;
        } catch (ReconsultNeedsReview) {
            $this->notifyWarning(__('cobros-filament::qr.messages.reconsult_review'));

            return;
        } catch (CobrosException|Throwable $exception) {
            $this->notifyError($exception->getMessage());

            return;
        }

        $this->replacePaymentWith($charge);

        Notification::make()
            ->title(__('cobros-filament::qr.messages.regenerated'))
            ->success()
            ->send();
    }

    public function voidPayment(): void
    {
        $payment = $this->payment();

        if (! $payment instanceof Payment) {
            return;
        }

        try {
            $gateway = Cobros::driver((string) $payment->driver);
        } catch (Throwable) {
            $this->notifyError(__('cobros-filament::qr.messages.cancel_failed'));

            return;
        }

        if (! $gateway instanceof CancelsQrCharges) {
            $this->notifyWarning(__('cobros-filament::qr.messages.cancel_unsupported'));

            return;
        }

        try {
            app(ChargeFlow::class)->cancelStrict($payment);
        } catch (CancelNotConfirmed) {
            $this->notifyError(__('cobros-filament::qr.messages.cancel_not_confirmed'));

            return;
        } catch (Throwable $exception) {
            $this->notifyError($exception->getMessage());

            return;
        }

        $payment->forceFill([
            'status' => PaymentStatus::Cancelled,
            'rejected_at' => now(),
        ])->save();

        $this->hydrateFromPayment($payment->refresh());

        Notification::make()
            ->title(__('cobros-filament::qr.messages.cancelled'))
            ->success()
            ->send();
    }

    private function payment(): ?Payment
    {
        $payment = Payment::query()->find($this->paymentId);

        return $payment instanceof Payment ? $payment : null;
    }

    private function hydrateFromPayment(?Payment $payment = null): void
    {
        $payment ??= $this->payment();

        if (! $payment instanceof Payment) {
            return;
        }

        /** @var array<string, mixed> $metadata */
        $metadata = (array) $payment->metadata;

        $this->paymentId = (int) $payment->getKey();
        $this->amount = $payment->amount->format();
        $this->qrImageUrl = isset($metadata['qr_image_url']) && is_string($metadata['qr_image_url'])
            ? $metadata['qr_image_url']
            : null;
        $this->qrPayload = isset($metadata['qr_payload']) && is_string($metadata['qr_payload'])
            ? $metadata['qr_payload']
            : null;
        $this->expiresAt = $payment->getAttribute('expires_at')?->format('d/m/Y H:i');
        $this->status = $payment->status?->label();
        $this->completed = $payment->isCompleted();
        $this->canRegenerate = ! $this->completed;
    }

    /**
     * Tras regenerar, el pago vigente es el nuevo QR del cobro.
     */
    private function replacePaymentWith(Charge $charge): void
    {
        $newPayment = $charge->payments()
            ->where('method', 'qr')
            ->orderByDesc('id')
            ->first();

        if ($newPayment instanceof Payment) {
            $this->hydrateFromPayment($newPayment);
        }
    }

    private function notifyError(string $message): void
    {
        Notification::make()->title($message)->danger()->send();
    }

    private function notifyWarning(string $message): void
    {
        Notification::make()->title($message)->warning()->send();
    }
}
