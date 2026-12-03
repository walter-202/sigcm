<?php

declare(strict_types=1);

namespace Walter\Cobros\Data;

use Walter\Cobros\Money;

/**
 * Lote saliente de transferencias.
 */
final readonly class PayoutBatch
{
    /**
     * @param  list<array{account: string, amount: Money, reference: string}>  $lines
     */
    public function __construct(
        public string $reference,
        public array $lines,
        public ?string $description = null,
    ) {}
}
