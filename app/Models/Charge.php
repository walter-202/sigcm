<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Events\ChargePaid;
use Walter\Cobros\Models\Charge as CoreCharge;
use Walter\Cobros\Money;

/**
 * Cobro de SIGCM (#38).
 *
 * Extiende el cobro del core para que las relaciones apunten a los modelos de la
 * app (pago con verificación) y para añadir los accesos propios de la cita.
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

    /**
     * Suma el importe pagado y cierra el cobro cuando cubre el total.
     *
     * Se sobrescribe para escribir en la columna `paid_amount_cents` con
     * `forceFill`; el `setRawAttributes` del core reemplaza los originales y el
     * `save()` siguiente no detecta cambios, así que el pago parcial no se
     * persistía.
     */
    public function applyPaidAmount(Money $amount): void
    {
        $paid = ($this->paid_amount ?? Money::zero($this->amount->currency))->add($amount);

        $this->forceFill([
            'paid_amount_cents' => $paid->cents,
            'status' => $paid->greaterThan($this->amount) || $paid->equals($this->amount)
                ? ChargeState::Paid
                : $this->status,
            'paid_at' => $this->paid_at ?? now(),
        ])->save();

        if ($this->status === ChargeState::Paid) {
            ChargePaid::dispatch($this);
        }
    }
}
