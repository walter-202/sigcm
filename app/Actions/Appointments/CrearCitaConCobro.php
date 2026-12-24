<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Contracts\ClinicalNotifier;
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
     * @template T of Model
     *
     * @param  Closure(): T  $createAppointment
     * @return array{appointment: T, charge: ?Charge}
     */
    public function handle(Closure $createAppointment): array
    {
        $result = DB::transaction(function () use ($createAppointment): array {
            $appointment = $createAppointment();
            $charge = $appointment instanceof Appointment
                ? $this->sincronizarCobroDeCita->execute($appointment)
                : null;

            return [
                'appointment' => $appointment,
                'charge' => $charge,
            ];
        });

        // Una falla de la campana no invalida la reserva ya guardada.
        $appointment = $result['appointment'];
        if ($appointment instanceof Appointment) {
            rescue(fn () => app(ListaDeEspera::class)->reservar($appointment));
            rescue(fn () => app(ClinicalNotifier::class)->appointmentCreated($appointment, $appointment->created_by_user_id));
        }

        return $result;
    }
}
