<?php

declare(strict_types=1);

namespace Walter\Cobros\Data;

use DateTimeInterface;
use Walter\Cobros\Money;

/**
 * Datos mínimos para pedir un QR al banco.
 */
final readonly class QrRequest
{
    /**
     * @param  array<string, mixed>  $metadata  Datos no secretos del comercio.
     */
    public function __construct(
        public string $reference,
        public Money $amount,
        public string $description,
        public DateTimeInterface $expiresAt,
        public string $idempotencyKey,
        public ?string $gloss = null,
        public array $metadata = [],
    ) {}
}
