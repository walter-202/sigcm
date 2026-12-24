<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Walter\WhatsApp\Data\WhatsAppSendResult;

final class WhatsAppMessageSent
{
    use Dispatchable;

    public function __construct(
        public readonly WhatsAppSendResult $result,
        public readonly ?int $tenantId,
    ) {}
}
