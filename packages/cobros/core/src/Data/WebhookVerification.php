<?php

declare(strict_types=1);

namespace Walter\Cobros\Data;

use Walter\Cobros\Enums\WebhookVerdict;

/**
 * Resultado de verificar un aviso del banco.
 */
final readonly class WebhookVerification
{
    public function __construct(
        public WebhookVerdict $verdict,
        public ?string $externalId = null,
        public ?string $reason = null,
    ) {}

    public static function signed(?string $externalId = null): self
    {
        return new self(WebhookVerdict::Signed, $externalId);
    }

    public static function unsignedNeedsPoll(?string $externalId = null, ?string $reason = null): self
    {
        return new self(WebhookVerdict::UnsignedNeedsPoll, $externalId, $reason);
    }

    public static function invalid(string $reason): self
    {
        return new self(WebhookVerdict::Invalid, null, $reason);
    }
}
