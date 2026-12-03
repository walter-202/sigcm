<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Scopes\CobrosSiteScope;
use Walter\Cobros\Models\Payment as CorePayment;

/**
 * Pago de SIGCM (#39).
 *
 * El core ya conoce el estado `pending_verification` y los campos de
 * verificación; la app añade el aislamiento por sede.
 */
class Payment extends CorePayment
{
    protected $table = 'cobros_payments';

    protected static function booted(): void
    {
        parent::booted();

        static::addGlobalScope(new CobrosSiteScope);
    }
}
