<?php

declare(strict_types=1);

namespace App\Support\Cobros;

use App\Filament\Resources\Charges\ChargeResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;

/**
 * Arma los avisos de cobros en la campana del panel.
 *
 * Filament solo pinta en la campana los registros cuyo `data->format` es
 * `filament`; una `Notification` de Laravel a secas queda en la tabla pero no se
 * ve. Además, el aviso lleva una acción que abre el cobro, para no obligar a
 * buscarlo a mano. Por eso se usa el constructor de Filament en un solo lugar.
 */
final class PaymentNotificationFactory
{
    public static function reported(Payment $payment): Notification
    {
        return Notification::make()
            ->title(__('caja.notifications.reported_title'))
            ->body(__('caja.notifications.reported_body'))
            ->icon('heroicon-o-banknotes')
            ->iconColor('info')
            ->actions([self::openChargeAction($payment, __('sigcm.notifications.view_action'))]);
    }

    /**
     * Transferencia recién registrada que espera verificación.
     */
    public static function pendingVerification(Payment $payment): Notification
    {
        return Notification::make()
            ->title(__('caja.notifications.pending_title'))
            ->body(__('caja.notifications.pending_body', [
                'amount' => $payment->amount?->format() ?? '',
                'reference' => self::reference($payment),
            ]))
            ->icon('heroicon-o-banknotes')
            ->iconColor('warning')
            ->actions([
                self::openChargeAction($payment, __('caja.notifications.open_charge')),
            ]);
    }

    public static function requiresReview(Payment $payment): Notification
    {
        return Notification::make()
            ->title(__('caja.notifications.review_title'))
            ->body(__('caja.notifications.review_body'))
            ->icon('heroicon-o-exclamation-triangle')
            ->iconColor('warning')
            ->actions([self::openChargeAction($payment, __('caja.notifications.open_charge'))]);
    }

    /**
     * Resultado de la verificación, para quien registró el pago.
     */
    public static function verificationResult(Payment $payment, bool $verified, ?string $reason = null): Notification
    {
        $notification = Notification::make()
            ->title(__($verified ? 'caja.notifications.verified_title' : 'caja.notifications.rejected_title'))
            ->body(__($verified ? 'caja.notifications.verified_body' : 'caja.notifications.rejected_body', [
                'amount' => $payment->amount?->format() ?? '',
                'reference' => self::reference($payment),
                'reason' => (string) $reason,
            ]))
            ->icon($verified ? 'heroicon-o-check-circle' : 'heroicon-o-x-circle')
            ->iconColor($verified ? 'success' : 'danger')
            ->actions([
                self::openChargeAction($payment, __('caja.notifications.open_charge')),
            ]);

        return $notification;
    }

    /**
     * Acción que abre la ficha del cobro del pago.
     */
    private static function openChargeAction(Payment $payment, string $label): Action
    {
        $chargeId = $payment->getAttribute('charge_id');

        $url = $chargeId !== null
            ? ChargeResource::getUrl('view', ['record' => $chargeId])
            : ChargeResource::getUrl('index');

        return Action::make('abrirCobro')
            ->label($label)
            ->url($url)
            ->button();
    }

    private static function reference(Payment $payment): string
    {
        $reference = $payment->getAttribute('reference');

        return filled($reference) ? (string) $reference : (string) $payment->public_id;
    }

    /**
     * Cobro del pago, si se necesita para un mensaje (no se usa hoy).
     */
    public static function chargeOf(Payment $payment): ?Charge
    {
        $charge = $payment->charge;

        return $charge instanceof Charge ? $charge : null;
    }
}
