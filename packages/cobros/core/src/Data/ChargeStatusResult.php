<?php

declare(strict_types=1);

namespace Walter\Cobros\Data;

use DateTimeInterface;
use Walter\Cobros\Enums\ChargeStatus;
use Walter\Cobros\Money;

/**
 * Respuesta normalizada a una consulta de estado.
 */
final readonly class ChargeStatusResult
{
    public function __construct(
        public RemoteStatus $status,
        public ?Money $paidAmount = null,
        public ?DateTimeInterface $paidAt = null,
        public ?string $bankReference = null,
        public ?string $receiptNumber = null,
    ) {}

    public function isPaid(): bool
    {
        return $this->status->status === ChargeStatus::Paid;
    }
}
