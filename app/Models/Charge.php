<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Walter\Cobros\Models\Charge as CoreCharge;

/**
 * Cobro de SIGCM (#38).
 *
 * Extiende el cobro del core solo para añadir los accesos propios de la cita y
 * del servicio. La lógica de montos y estados vive en el paquete, que ya usa
 * `CobrosServiceProvider::paymentModel()` para las relaciones.
 */
class Charge extends CoreCharge
{
    protected $table = 'cobros_charges';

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
