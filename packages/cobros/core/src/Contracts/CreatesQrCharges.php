<?php

declare(strict_types=1);

namespace Walter\Cobros\Contracts;

use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Data\QrRequest;
use Walter\Cobros\Data\QrResult;

/**
 * Capacidad: generar un cobro con QR.
 */
interface CreatesQrCharges
{
    public function createQr(QrRequest $request, GatewayContext $context): QrResult;
}
