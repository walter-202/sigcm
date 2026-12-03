<?php

declare(strict_types=1);

namespace Walter\Cobros\Contracts;

use Walter\Cobros\Data\ChargeStatusResult;
use Walter\Cobros\Data\GatewayContext;

/**
 * Capacidad: consultar el estado real de un cobro en el banco.
 */
interface QueriesChargeStatus
{
    public function queryChargeStatus(string $externalId, GatewayContext $context): ChargeStatusResult;
}
