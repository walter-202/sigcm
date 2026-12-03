<?php

declare(strict_types=1);

namespace Walter\Cobros\Contracts;

use DateTimeInterface;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Data\StatementLine;

/**
 * Capacidad: listar pagos confirmados en un rango (conciliación).
 */
interface ListsPaidCharges
{
    /**
     * @return iterable<int, StatementLine>
     */
    public function listPaidCharges(DateTimeInterface $from, DateTimeInterface $to, GatewayContext $context): iterable;
}
