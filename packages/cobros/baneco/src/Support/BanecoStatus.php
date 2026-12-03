<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Support;

use Walter\Cobros\Data\RemoteStatus;
use Walter\Cobros\Enums\ChargeStatus;

/**
 * Estado del cobro según Baneco QR Simple.
 *
 * El estado sale **solo** de `statusQrCode` (o su variante `statusQRCode`):
 *
 * - `0` pendiente (el QR está vigente y nadie pagó todavía),
 * - `1` pagado,
 * - `9` anulado (por el comercio o por vencimiento del banco).
 *
 * `responseCode` es el resultado de la llamada HTTP (`0` = éxito) y **nunca**
 * se interpreta como estado: un `responseCode: 0` con `statusQrCode: 1` es un
 * pago, y un `responseCode: 9` en la anulación es un error de negocio, no un
 * «anulado».
 *
 * Cualquier otro `statusQrCode` queda como `Unknown` para revisión humana.
 */
final class BanecoStatus
{
    public const string FIELD = 'statusQrCode';

    public const string FIELD_ALTERNATE = 'statusQRCode';

    public const string PENDING = '0';

    public const string PAID = '1';

    public const string CANCELLED = '9';

    /**
     * Convierte el código de estado del banco al estado normalizado.
     */
    public static function map(string|int|null $code): RemoteStatus
    {
        $raw = trim((string) $code);

        return match ($raw) {
            self::PENDING => new RemoteStatus($raw, ChargeStatus::Pending),
            self::PAID => new RemoteStatus($raw, ChargeStatus::Paid),
            self::CANCELLED => new RemoteStatus($raw, ChargeStatus::Cancelled),
            default => RemoteStatus::unknown($raw === '' ? 'N/A' : $raw),
        };
    }

    /**
     * Extrae el código de estado de una respuesta del banco.
     *
     * Acepta `statusQrCode` y `statusQRCode` porque el PDF usa ambas formas en
     * distintos ejemplos; no se acepta ningún otro campo como estado.
     *
     * @param  array<string, mixed>  $body
     */
    public static function fromResponse(array $body): RemoteStatus
    {
        $code = $body[self::FIELD] ?? $body[self::FIELD_ALTERNATE] ?? null;

        if (! is_string($code) && ! is_int($code)) {
            return RemoteStatus::unknown('N/A');
        }

        return self::map($code);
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
