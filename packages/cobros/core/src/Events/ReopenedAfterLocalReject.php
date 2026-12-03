<?php

declare(strict_types=1);

namespace Walter\Cobros\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Walter\Cobros\Models\Payment;

/**
 * Un pago que rechazamos localmente resultó pagado en el banco.
 *
 * Decisión B2: se aplica igual (como clinic CLN-01) y este evento deja el rastro
 * para que la caja y la bitácora lo muestren.
 */
final class ReopenedAfterLocalReject
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(public readonly Payment $payment) {}
}
