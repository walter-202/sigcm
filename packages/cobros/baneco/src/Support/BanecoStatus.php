<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Support;

use Walter\Cobros\Data\RemoteStatus;
use Walter\Cobros\Enums\ChargeStatus;

/**
 * Códigos de estado de Baneco QR Simple.
 *
 * El banco documenta tres estados en la consulta del pago:
 *
 * - `0` pendiente (el QR está vigente y nadie pagó todavía),
 * - `1` pagado,
 * - `9` anulado (por el comercio o por vencimiento del banco).
 *
 * Cualquier otro código queda como `Unknown` para que el núcleo lo mande a
 * revisión humana en lugar de inventar un estado.
 */
final class BanecoStatus
{
    public const string PENDING = '0';

    public const string PAID = '1';

    public const string CANCELLED = '9';

    /**
     * Convierte el código crudo del banco al estado normalizado.
     */
    public static function map(string|int|null $code, ?string $message = null): RemoteStatus
    {
        $raw = trim((string) $code);

        return match ($raw) {
            self::PENDING => new RemoteStatus($raw, ChargeStatus::Pending, $message),
            self::PAID => new RemoteStatus($raw, ChargeStatus::Paid, $message),
            self::CANCELLED => new RemoteStatus($raw, ChargeStatus::Cancelled, $message),
            default => RemoteStatus::unknown($raw === '' ? 'N/A' : $raw, $message),
        };
    }

    /**
     * Indica si el código corresponde a un pago confirmado.
     */
    public static function isPaid(string|int|null $code): bool
    {
        return trim((string) $code) === self::PAID;
    }

    /**
     * Indica si el código corresponde a una anulación confirmada.
     */
    public static function isCancelled(string|int|null $code): bool
    {
        return trim((string) $code) === self::CANCELLED;
    }
}
