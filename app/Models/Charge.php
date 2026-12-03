<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Scopes\CobrosSiteScope;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Walter\Cobros\Models\Charge as CoreCharge;

/**
 * Cobro de SIGCM (#38).
 *
 * Extiende el cobro del core para añadir los accesos propios de la cita y del
 * servicio y el aislamiento por sede de la aplicación ({@see CobrosSiteScope}).
 */
class Charge extends CoreCharge
{
    protected $table = 'cobros_charges';

    protected static function booted(): void
    {
        parent::booted();

        static::addGlobalScope(new CobrosSiteScope);
    }

    /**
     * @return BelongsTo<Appointment, $this>
     */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class, 'appointment_id');
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    public function isRefundPending(): bool
    {
        return $this->getAttribute('refund_pending_cents') !== null;
    }
}
