<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Contracts\ClinicalNotifier;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Walter\Cobros\Models\Charge;

/**
 * Ejecuta de forma atómica el alta de la cita y la generación de su cobro congelado.
 */
final class CrearCitaConCobro
{
    public function __construct(
        private SincronizarCobroDeCita $sincronizarCobroDeCita,
        private ListaDeEspera $lista,
    ) {}

    /**
     * @template T of Model
     *
     * @param  Closure(): T  $createAppointment
     * @return array{appointment: T, charge: ?Charge}
     */
    public function handle(Closure $createAppointment, int $doctorId, int $patientId, ?int $waitlistId = null): array
    {
        $result = DB::transaction(function () use ($createAppointment, $doctorId, $patientId, $waitlistId): array {
            $offer = $waitlistId === null ? null : $this->lista->bloquearOferta(Auth::user(), $waitlistId);
            // Las exclusiones GiST siguen siendo la garantía final. Serializar las
            // altas por médico y luego paciente evita que dos inserciones entre
            // sedes esperen mutuamente al comprobar ambos intervalos.
            Doctor::query()->whereKey($doctorId)->lockForUpdate()->firstOrFail(['id']);
            Patient::query()->whereKey($patientId)->lockForUpdate()->firstOrFail(['id']);

            $appointment = $createAppointment();
            $charge = $appointment instanceof Appointment
                ? $this->sincronizarCobroDeCita->execute($appointment)
                : null;

            if ($appointment instanceof Appointment) {
                $this->lista->reservar($appointment, $offer);
            }

            return [
                'appointment' => $appointment,
                'charge' => $charge,
            ];
        });

        // Una falla de la campana no invalida la reserva ya guardada.
        $appointment = $result['appointment'];
        if ($appointment instanceof Appointment) {
            rescue(fn () => app(ClinicalNotifier::class)->appointmentCreated($appointment, $appointment->created_by_user_id));
        }

        return $result;
    }
}
