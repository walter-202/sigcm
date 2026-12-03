<?php

declare(strict_types=1);

namespace Walter\Cobros\Contracts;

use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Data\PayoutBatch;

/**
 * Capacidad: enviar lotes salientes (transferencias a terceros).
 */
interface SendsPayoutBatches
{
    public function sendPayoutBatch(PayoutBatch $batch, GatewayContext $context): string;
}
