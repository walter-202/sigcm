<?php

declare(strict_types=1);

namespace Walter\Cobros\Data;

use DateTimeInterface;
use Walter\Cobros\Enums\ChargeStatus;
use Walter\Cobros\Money;

/**
 * Línea de extracto o de listado de pagos confirmados.
 */
final readonly class StatementLine
{
    public function __construct(
        public string $externalId,
        public Money $amount,
        public DateTimeInterface $occurredAt,
        public ?string $reference = null,
        public ?string $description = null,
        public RemoteStatus $status = new RemoteStatus('PAID', ChargeStatus::Paid),
    ) {}
}
