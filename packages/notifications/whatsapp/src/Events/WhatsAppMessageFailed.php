<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Events;

use Illuminate\Foundation\Events\Dispatchable;

final class WhatsAppMessageFailed
{
    use Dispatchable;

    public function __construct(
        public readonly string $recipient,
        public readonly ?int $tenantId,
        public readonly string $reason,
    ) {}
}
