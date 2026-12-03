<?php

declare(strict_types=1);

namespace Walter\Cobros\Data;

use DateTimeInterface;
use Walter\Cobros\Enums\ChargeStatus;

/**
 * QR generado por el banco.
 */
final readonly class QrResult
{
    public function __construct(
        public string $externalId,
        public string $qrPayload,
        public ?string $qrImageUrl = null,
        public ?DateTimeInterface $bankExpiresAt = null,
        public ?string $deepLink = null,
        public RemoteStatus $status = new RemoteStatus('PENDING', ChargeStatus::Pending),
    ) {}
}
