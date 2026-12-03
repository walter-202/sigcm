<?php

declare(strict_types=1);

namespace App\Support\Cobros;

use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Models\Payment;

/**
 * Número de recibo correlativo por sede.
 *
 * El recibo se puede imprimir varias veces (reimpresión), así que el número
 * **se persiste** en `cobros_payments.receipt_number` la primera vez y no
 * cambia: dos impresiones del mismo pago muestran el mismo número.
 *
 * El correlativo es el de la sede del pago, en orden de pago: `REC-<sede>-000123`.
 * Se calcula sobre los pagos ya numerados de la sede, así que no depende de
 * secuencias de base de datos ni se rompe al borrar filas de prueba.
 */
final class ReceiptNumber
{
    /**
     * Asegura el número del pago y lo devuelve.
     */
    public static function for(Payment $payment): string
    {
        $existing = trim((string) $payment->getAttribute('receipt_number'));

        if ($existing !== '') {
            return $existing;
        }

        $siteId = (int) $payment->getAttribute((string) config('cobros.tenant.column', 'site_id'));
        $number = self::next($siteId);

        // `forceFill` y no `update`: el modelo del pago bloquea cambios de
        // estado por asignación masiva fuera de los flujos del núcleo.
        $payment->forceFill(['receipt_number' => $number])->save();

        return $number;
    }

    /**
     * Siguiente correlativo de la sede (sin persistir).
     */
    public static function next(int $siteId): string
    {
        /** @var class-string<Payment> $paymentModel */
        $paymentModel = CobrosServiceProvider::paymentModel();

        $prefix = 'REC-'.$siteId.'-';

        $used = $paymentModel::query()
            ->withoutGlobalScopes()
            ->where((string) config('cobros.tenant.column', 'site_id'), $siteId)
            ->where('receipt_number', 'like', $prefix.'%')
            ->pluck('receipt_number')
            ->map(static function (mixed $value) use ($prefix): int {
                $tail = substr((string) $value, strlen($prefix));

                return ctype_digit($tail) ? (int) $tail : 0;
            })
            ->max() ?? 0;

        return $prefix.str_pad((string) ($used + 1), 6, '0', STR_PAD_LEFT);
    }
}
