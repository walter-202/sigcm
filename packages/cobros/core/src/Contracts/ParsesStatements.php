<?php

declare(strict_types=1);

namespace Walter\Cobros\Contracts;

use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Data\StatementLine;

/**
 * Capacidad: interpretar un extracto bancario (PDF/CSV) que sube el usuario.
 */
interface ParsesStatements
{
    // TODO(#40): parseStatements(string $contents, GatewayContext $context): iterable<StatementLine>
}
