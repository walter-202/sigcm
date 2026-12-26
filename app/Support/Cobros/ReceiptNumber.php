<?php

declare(strict_types=1);

namespace App\Support\Cobros;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Payment;

/**
 * Número de recibo correlativo por sede y saldo posterior al pago (P0-B).
 *
 * Garantías:
 * - **Una sola asignación por pago**: si ya tiene número, se devuelve.
 * - **Sin duplicados bajo concurrencia**: la asignación ocurre dentro de una
 *   transacción con `SELECT … FOR UPDATE` sobre la fila de `receipt_sequences`
 *   de la sede (se crea si no existe) y con el índice único parcial
 *   `(site_id, receipt_number)` como red. Si dos procesos compiten, uno espera
 *   al lock y toma el siguiente número; ante una violación de unicidad se
 *   reintenta una vez.
 * - **Orden de pago**: el número se asigna cuando el pago se completa
 *   (`assignIfCompleted`), no al imprimir. La ruta del recibo solo lo lee y, para
 *   pagos antiguos sin número, lo asigna por la misma vía bloqueada.
 */
final class ReceiptNumber
{
    /**
     * Asigna el número y el saldo posterior si el pago está completado.
     */
    public static function assignIfCompleted(Payment $payment, ?int $balanceAfterCents = null): void
    {
        if ($payment->status !== PaymentStatus::Completed) {
            return;
        }

        if (self::resolveSiteId($payment) === null) {
            return;
        }

        self::assign($payment, $balanceAfterCents);
    }

    /**
     * Asegura el número del pago y lo devuelve (reimpresión = mismo número).
     */
    public static function for(Payment $payment): string
    {
        return self::assign($payment);
    }

    /**
     * Asigna número y saldo posterior dentro de una transacción bloqueada.
     */
    private static function assign(Payment $payment, ?int $balanceAfterCents = null): string
    {
        $existing = trim((string) $payment->getAttribute('receipt_number'));

        if ($existing !== '') {
            return $existing;
        }

        $siteId = self::resolveSiteId($payment);

        if ($siteId === null) {
            throw new InvalidArgumentException('No se puede asignar número de recibo a un pago sin sede.');
        }

        $attempts = 0;

        while (true) {
            $attempts++;

            try {
                return DB::transaction(function () use ($payment, $siteId, $balanceAfterCents): string {
                    // Otra impresión pudo numerar el pago mientras esperábamos.
                    $locked = $payment->newQueryWithoutScopes()->lockForUpdate()->findOrFail($payment->getKey());
                    if (self::resolveSiteId($locked) !== $siteId || $locked->status !== PaymentStatus::Completed) {
                        throw new InvalidArgumentException(__('caja.errors.payment_not_completed'));
                    }

                    $existing = trim((string) $locked->getAttribute('receipt_number'));
                    if ($existing !== '') {
                        $payment->refresh();

                        return $existing;
                    }

                    $number = self::nextLocked($siteId);

                    $locked->forceFill([
                        'receipt_number' => $number,
                        'balance_after_cents' => $balanceAfterCents ?? self::balanceAfter($locked),
                    ])->save();

                    $payment->refresh();

                    return $number;
                });
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempts >= 2) {
                    throw $exception;
                }

                // Otro proceso ganó la carrera: se relee el pago y se reintenta.
                $payment->refresh();

                if (trim((string) $payment->getAttribute('receipt_number')) !== '') {
                    return (string) $payment->getAttribute('receipt_number');
                }
            }
        }
    }

    /**
     * Resuelve la sede del pago (o su cobro) validando que no sea nula/cero.
     */
    private static function resolveSiteId(Payment $payment): ?int
    {
        $tenant = (string) config('cobros.tenant.column', 'site_id');
        $rawSiteId = $payment->getAttribute($tenant) ?? $payment->charge?->getAttribute($tenant);

        if ($rawSiteId === null || (int) $rawSiteId <= 0) {
            return null;
        }

        return (int) $rawSiteId;
    }

    /**
     * Siguiente correlativo de la sede, con la fila del contador bloqueada.
     */
    private static function nextLocked(int $siteId): string
    {
        $tenant = (string) config('cobros.tenant.column', 'site_id');

        $row = DB::table('receipt_sequences')
            ->where($tenant, $siteId)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            // Alta del contador; el `insertOrIgnore` tolera la carrera de dos
            // procesos creando la fila a la vez.
            DB::table('receipt_sequences')->insertOrIgnore([
                $tenant => $siteId,
                'last_number' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $row = DB::table('receipt_sequences')
                ->where($tenant, $siteId)
                ->lockForUpdate()
                ->first();
        }

        $next = ((int) ($row->last_number ?? 0)) + 1;

        // Si ya hay recibos con números más altos (datos importados o migración),
        // el contador no puede quedar por detrás.
        $maxIssued = self::maxIssued($siteId);

        if ($next <= $maxIssued) {
            $next = $maxIssued + 1;
        }

        DB::table('receipt_sequences')
            ->where($tenant, $siteId)
            ->update(['last_number' => $next, 'updated_at' => now()]);

        return 'REC-'.$siteId.'-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Mayor correlativo ya emitido de la sede.
     */
    private static function maxIssued(int $siteId): int
    {
        /** @var class-string<Payment> $paymentModel */
        $paymentModel = CobrosServiceProvider::paymentModel();

        // El orden numérico conserva los saltos importados y el paso de seis
        // a siete dígitos. La expresión coincide con el índice parcial de PG.
        $suffix = "substring(receipt_number from '^REC-[0-9]+-([0-9]+)$')::numeric";
        $latest = $paymentModel::query()
            ->withoutGlobalScopes()
            ->where((string) config('cobros.tenant.column', 'site_id'), $siteId)
            ->whereNotNull('receipt_number')
            ->where('receipt_number', 'like', 'REC-'.$siteId.'-%')
            ->orderByRaw($suffix.' DESC NULLS LAST')
            ->toBase()
            ->first([DB::raw($suffix.' AS sequence_number')]);

        return (int) ($latest->sequence_number ?? 0);
    }

    /**
     * Saldo del cobro tras este pago: total menos la suma de los pagos
     * completados hasta este (por fecha de completado y, a igualdad, por id).
     */
    private static function balanceAfter(Payment $payment): ?int
    {
        $charge = $payment->charge;

        if ($charge === null) {
            return null;
        }

        $completedAt = $payment->getAttribute('completed_at') ?? now();
        $paymentId = (int) $payment->getKey();

        $paidUntil = (int) $charge->payments()
            ->withoutGlobalScopes()
            ->where('status', PaymentStatus::Completed->value)
            ->where(function ($query) use ($completedAt, $paymentId): void {
                $query->where('completed_at', '<', $completedAt)
                    ->orWhere(function ($sameTime) use ($completedAt, $paymentId): void {
                        $sameTime->where('completed_at', $completedAt)->where('id', '<=', $paymentId);
                    });
            })
            ->sum('amount_cents');

        $charge->refresh();

        $total = (int) $charge->getAttribute('amount_cents');

        return max(0, $total - $paidUntil);
    }
}
