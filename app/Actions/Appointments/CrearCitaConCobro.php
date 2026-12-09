<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Models\Appointment;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Walter\Cobros\Models\Charge;

/**
 * Ejecuta de forma atómica el alta de la cita y la generación de su cobro congelado.
 */
final class CrearCitaConCobro
{
    public function __construct(
        private SincronizarCobroDeCita $sincronizarCobroDeCita,
    ) {}

    /**
     * @param  Closure(): Model  $createAppointment
     * @return array{appointment: Model, charge: ?Charge}
     */
    public function handle(Closure $createAppointment): array
    {
        return DB::transaction(function () use ($createAppointment): array {
            $appointment = $createAppointment();
            $charge = $appointment instanceof Appointment
                ? $this->sincronizarCobroDeCita->execute($appointment)
                : null;

            return [
                'appointment' => $appointment,
                'charge' => $charge,
            ];
        });
    }
}
