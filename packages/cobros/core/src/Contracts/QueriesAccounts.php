<?php

declare(strict_types=1);

namespace Walter\Cobros\Contracts;

use Walter\Cobros\Data\GatewayContext;

/**
 * Capacidad: consultar cuentas y saldos del comercio.
 */
interface QueriesAccounts
{
    /**
     * @return array<string, mixed>
     */
    public function accounts(GatewayContext $context): array;
}
