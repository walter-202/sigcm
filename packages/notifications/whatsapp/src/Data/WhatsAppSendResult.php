<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Data;

/**
 * Resultado de un envío exitoso a WhatsApp Cloud API.
 */
final readonly class WhatsAppSendResult
{
    public function __construct(
        public ?string $messageId,
        public string $recipient,
        public int $httpStatus,
        public bool $usedTemplate,
    ) {}
}
