<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Enums;

/**
 * Estado del ciclo de vida de una factura SIAT.
 */
enum SiatInvoiceStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Observed = 'observed';
    case Failed = 'failed';
    case Annulled = 'annulled';

    public const int CODIGO_VALIDADA = 908;

    public const int CODIGO_OBSERVADA = 904;

    public const int CODIGO_ANULADA = 905;

    public static function fromCodigoEstado(?int $codigoEstado, bool $transaccion): self
    {
        if ($codigoEstado === self::CODIGO_VALIDADA) {
            return self::Accepted;
        }

        if ($codigoEstado === self::CODIGO_ANULADA) {
            return self::Annulled;
        }

        if ($codigoEstado === self::CODIGO_OBSERVADA) {
            return self::Observed;
        }

        return $transaccion ? self::Pending : self::Failed;
    }

    public function isAccepted(): bool
    {
        return $this === self::Accepted;
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Accepted, self::Annulled], true);
    }

    public function label(): string
    {
        return (string) __("cobros-siat::messages.status.{$this->value}");
    }
}
