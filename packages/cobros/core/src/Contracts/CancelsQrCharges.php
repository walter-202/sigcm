<?php

declare(strict_types=1);

namespace Walter\Cobros\Contracts;

use Walter\Cobros\Data\GatewayContext;

/**
 * Capacidad: anular un cobro con QR todavía no pagado.
 */
interface CancelsQrCharges
{
    public function cancelQr(string $externalId, GatewayContext $context): void;
}
