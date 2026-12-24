<?php

declare(strict_types=1);

namespace Walter\Waitlist\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Walter\Waitlist\Models\WaitlistEntry;

final class WaitlistOfferExpired
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(public readonly WaitlistEntry $entry) {}
}
