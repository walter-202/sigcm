<?php

declare(strict_types=1);

namespace Walter\Cobros\Data;

use Walter\Cobros\Enums\ChargeStatus;

/**
 * Código crudo del banco con su interpretación.
 *
 * Si el código no está mapeado, `status` queda en `Unknown` y se conserva el
 * valor original para que un humano lo revise sin perder información.
 */
final readonly class RemoteStatus
{
    public function __construct(
        public string $rawCode,
        public ChargeStatus $status = ChargeStatus::Unknown,
        public ?string $message = null,
    ) {}

    public static function unknown(string $rawCode, ?string $message = null): self
    {
        return new self($rawCode, ChargeStatus::Unknown, $message);
    }

    public function isKnown(): bool
    {
        return $this->status !== ChargeStatus::Unknown;
    }
}
