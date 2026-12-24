<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Data;

use Walter\Cobros\Siat\Enums\SiatInvoiceStatus;

/**
 * Resultado normalizado de recepción o verificación de factura en SIAT.
 */
final readonly class SiatReceiptResult
{
    public function __construct(
        public SiatInvoiceStatus $status,
        public ?int $codigoEstado,
        public ?string $codigoRecepcion,
        public ?string $mensaje,
    ) {}
}
