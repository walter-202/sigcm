<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Walter\Cobros\Siat\Models\SiatInvoice;

final class SiatInvoiceFailed
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly SiatInvoice $invoice,
        public readonly string $reason,
    ) {}
}
