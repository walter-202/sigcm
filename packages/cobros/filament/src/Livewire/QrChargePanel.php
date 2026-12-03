<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Livewire;

use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;
use Walter\Cobros\Contracts\CancelsQrCharges;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Exceptions\CancelNotConfirmed;
use Walter\Cobros\Exceptions\CobrosException;
use Walter\Cobros\Exceptions\ReconsultNeedsReview;
use Walter\Cobros\Facades\Cobros;
use Walter\Cobros\Filament\Support\QrImageResolver;
use Walter\Cobros\Filament\Support\SiteAccess;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Support\ChargeFlow;

/**
 * Contenido del modal «Cobrar con QR».
 *
 * Es un componente Livewire aparte para que `wire:poll.3s` refresque **solo**
 * este panel: consulta el estado local del pago (la base), nunca al banco.
 *
 * Seguridad (SIG-COB-50, ronda 1):
 * - `paymentId` va `#[Locked]`: el navegador no puede cambiarlo.
 * - Cada método público resuelve el pago con el modelo de la app (con scope de
 *   sede) y aborta si el usuario no opera esa sede o no puede cobrar. Un pago
 *   ajeno se comporta como inexistente: no se muestra y no se llama al banco.
 * - Solo se habla con el banco para un pago QR en `processing`/`requires_review`.
 *
 * Cuando el pago pasa a `completed` avisa una sola vez y emite
 * `cobros-qr-completed` para que la acción cierre el modal.
 */
class QrChargePanel extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    #[Locked]
    public int $paymentId;

    public string $amount = '';

    public ?string $qrImageUrl = null;

    public ?string $qrPayload = null;

    public ?string $expiresAt = null;

    public ?string $status = null;

    public bool $completed = false;

    public bool $cancelled = false;

    /** Solo para pagos QR abiertos y para volver a generar tras anular. */
    public bool $canRegenerate = false;

    /** Solo para pagos QR abiertos de un driver que sabe anular. */
    public bool $canVoid = false;

    public function mount(int $paymentId): void
    {
        $this->paymentId = $paymentId;

        $payment = $this->authorizedPayment();

        if (! $payment instanceof Payment) {
            abort(404);
        }

        $this->hydrateFromPayment($payment);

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
        $payment = $this->authorizedPayment();

        if (! $payment instanceof Payment) {
            return;
        }

        $wasCompleted = $this->completed;

        $this->hydrateFromPayment($payment);

        if ($payment->isCompleted() && ! $wasCompleted) {
            $this->completed = true;
            $this->notifyCompleted($payment);
            $this->dispatch('cobros-qr-completed', paymentId: $this->paymentId);
        }
    }

    /**
     * Regenerar: anula el QR viejo (estricto) y crea uno nuevo.
     *
     * Si el banco confirma la anulación pero la reconsulta dice que el viejo se
     * pagó, `ChargeFlow::regenerate()` devuelve **ese** pago completado: se
     * muestra el toast de pago confirmado y se cierra, nunca «QR nuevo».
     */
    public function regenerate(): void
    {
        $payment = $this->authorizedPayment();
        $charge = $payment instanceof Payment ? SiteAccess::findChargeOf($payment) : null;

        if (! $payment instanceof Payment || ! $charge instanceof Charge) {
            return;
        }

        if (! SiteAccess::isOpenQr($payment) && $payment->status !== PaymentStatus::Cancelled && $payment->status !== PaymentStatus::Rejected) {
            return;
        }

        try {
            $result = app(ChargeFlow::class)->regenerate($charge, $payment);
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

        if ($result->isCompleted()) {
            // La reconsulta encontró pagado el QR viejo.
            $this->hydrateFromPayment($result);
            $this->completed = true;
            $this->notifyCompleted($result);
            $this->dispatch('cobros-qr-completed', paymentId: (int) $result->getKey());

            return;
        }

        $this->hydrateFromPayment($result);

        Notification::make()
            ->title(__('cobros-filament::qr.messages.regenerated'))
            ->success()
            ->send();
    }

    /**
     * «Anular QR» como acción **del propio panel**, con confirmación de servidor.
     *
     * Antes la confirmación vivía en una acción hermana de la página: montarla
     * reemplazaba el modal `cobrarConQr` y dejaba la ventana vacía (B5). Al
     * vivir aquí, el modal del QR sigue montado y, tras confirmar, se refresca
     * con el pago anulado (solo «Regenerar», sin «Anular QR»).
     */
    public function anularQrAction(): Action
    {
        return Action::make('anularQr')
            ->label(__('cobros-filament::qr.void'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('cobros-filament::qr.void'))
            ->modalDescription(__('cobros-filament::qr.confirm_void'))
            ->modalSubmitActionLabel(__('cobros-filament::qr.void'))
            ->visible(fn (): bool => $this->canVoid)
            ->authorize(fn (): bool => $this->canVoid)
            ->action(fn (): null => $this->voidPayment());
    }

    /**
     * Anula el QR **en el banco**. Solo se ejecuta desde la acción confirmada
     * del panel (`anularQrAction`), que vuelve a autorizar en el servidor.
     */
    public function voidPayment(): void
    {
        $payment = $this->authorizedPayment();

        if (! $payment instanceof Payment) {
            return;
        }

        if (! SiteAccess::isOpenQr($payment)) {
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

    /**
     * Pago visible y operable por el usuario; `null` si no (se trata como 404).
     */
    private function authorizedPayment(): ?Payment
    {
        $payment = SiteAccess::findPayment($this->paymentId);

        if (! $payment instanceof Payment) {
            return null;
        }

        if (! SiteAccess::userCanCharge(auth()->user(), (int) $payment->getAttribute((string) config('cobros.tenant.column', 'site_id')))) {
            return null;
        }

        return $payment;
    }

    private function hydrateFromPayment(?Payment $payment = null): void
    {
        $payment ??= $this->authorizedPayment();

        if (! $payment instanceof Payment) {
            return;
        }

        /** @var array<string, mixed> $metadata */
        $metadata = (array) $payment->metadata;

        $rawImageUrl = isset($metadata['qr_image_url']) && is_string($metadata['qr_image_url'])
            ? $metadata['qr_image_url']
            : null;
        $rawPayload = isset($metadata['qr_payload']) && is_string($metadata['qr_payload'])
            ? $metadata['qr_payload']
            : null;

        $this->paymentId = (int) $payment->getKey();
        $this->amount = $payment->amount->format();

        // El modal siempre necesita una imagen decodificable: si el driver solo
        // dio texto, aquí se genera el QR; si la URL no sirve, se descarta.
        $this->qrImageUrl = QrImageResolver::resolve($rawImageUrl, $rawPayload);

        // El payload solo se muestra como texto (nunca un PNG en base64).
        $this->qrPayload = is_string($rawPayload) && $rawPayload !== '' && ! QrImageResolver::isBase64Png($rawPayload)
            && ! QrImageResolver::isDataImage($rawPayload)
                ? $rawPayload
                : null;
        $this->expiresAt = $payment->getAttribute('expires_at')?->format('d/m/Y H:i');
        $this->status = $payment->status?->label();
        $this->completed = $payment->isCompleted();
        $this->cancelled = $payment->status === PaymentStatus::Cancelled;

        $isOpenQr = SiteAccess::isOpenQr($payment);

        // Un pago abierto se puede regenerar y anular. Uno anulado o vencido ya
        // no se anula, pero sí permite generar otro QR. Uno completado no ofrece
        // ninguna de las dos cosas.
        $this->canRegenerate = ! $this->completed
            && ($isOpenQr || $payment->status === PaymentStatus::Cancelled || $payment->status === PaymentStatus::Rejected);

        $this->canVoid = $isOpenQr;
    }

    private function notifyCompleted(Payment $payment): void
    {
        Notification::make()
            ->title(__('cobros-filament::qr.messages.completed'))
            ->body($payment->amount->format())
            ->success()
            ->send();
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
