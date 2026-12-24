<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Contracts\ClinicalNotifier;
use App\Data\Appointments\ReservarCitaData;
use App\Enums\AppointmentStatus;
use App\Exceptions\Domain\EstadoNoAgendable;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Support\Appointments\AppointmentSchedulePolicy;
use App\Support\Database\PostgresErrorTranslator;
use App\Support\Sites\CurrentSite;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reserva una cita nueva.
 *
 * Valida en servidor (pasado, horario de atención, solape del paciente y que el
 * médico y el paciente estén activos) y guarda dentro de su propia transacción.
 * Una cita nueva nace `pending` o `confirmed`, nunca en un estado atendido.
 */
final class ReservarCita
{
    public function __construct(private readonly PostgresErrorTranslator $translator) {}

    public function handle(ReservarCitaData $data): Appointment
    {
        $policy = AppointmentSchedulePolicy::for();
        $start = $policy->toLocal($data->startsAt);
        $end = $policy->toLocal($data->endsAt);

        $policy->assertStartIsSchedulable($start);
        $policy->assertEndsAfterStart($start, $end);
        $policy->assertEndIsSchedulable($end);

        $patient = Patient::query()->find($data->patientId);

        if (! $patient instanceof Patient || ! (bool) $patient->getAttribute('is_active')) {
            throw new InvalidArgumentException(__('sigcm.schedule.errors.patient_inactive'));
        }

        $doctor = Doctor::query()->find($data->doctorId);

        if (! $doctor instanceof Doctor || ! (bool) $doctor->getAttribute('is_active')) {
            throw new InvalidArgumentException(__('sigcm.schedule.errors.doctor_inactive'));
        }

        $policy->assertPatientHasNoOverlap($data->patientId, $start, $end);

        if (! in_array($data->status, AppointmentStatus::schedulableCases(), true)) {
            throw new EstadoNoAgendable($data->status);
        }

        $siteId = $this->resolveSiteId($data);
        $this->assertDoctorWorksAtSite($doctor, $siteId);

        try {
            $appointment = DB::transaction(function () use ($data, $siteId, $start, $end): Appointment {
                $appointment = Appointment::query()->create([
                    'patient_id' => $data->patientId,
                    'doctor_id' => $data->doctorId,
                    'site_id' => $siteId,
                    'service_id' => $data->serviceId,
                    'created_by_user_id' => $data->createdByUserId,
                    'starts_at' => $start,
                    'ends_at' => $end,
                    'status' => $data->status,
                    'reason' => $data->reason,
                ]);

                // La cita nace con su cobro y el precio de esa sede congelado,
                // igual que desde la página de alta: si no, crear desde el
                // calendario dejaba citas sin cobro.
                app(SincronizarCobroDeCita::class)->execute($appointment);

                return $appointment;
            });
        } catch (\Throwable $exception) {
            throw $this->translator->translate($exception);
        }

        app(ClinicalNotifier::class)->appointmentCreated($appointment, $data->createdByUserId);

        return $appointment;
    }

    /**
     * Sede explícita del Data, la sede actual de la sesión o, si el usuario solo
     * tiene una sede asignada, esa misma (evita obligarlo a elegir cuando no hay
     * ambigüedad).
     */
    private function resolveSiteId(ReservarCitaData $data): int
    {
        if ($data->siteId !== null) {
            return $data->siteId;
        }

        $user = Auth::user();

        $currentSiteId = app(CurrentSite::class)->resolveId($user);

        if ($currentSiteId !== null) {
            return $currentSiteId;
        }

        $available = app(CurrentSite::class)->availableFor($user);

        if ($available->count() === 1) {
            return (int) $available->first()->getKey();
        }

        throw new InvalidArgumentException(__('sedes.errors.site_required'));
    }

    /**
     * Un médico solo puede recibir citas en las sedes donde atiende.
     */
    private function assertDoctorWorksAtSite(Doctor $doctor, int $siteId): void
    {
        $worksThere = $doctor->sites()->whereKey($siteId)->exists();

        if (! $worksThere) {
            throw new InvalidArgumentException(__('sedes.errors.doctor_not_in_site'));
        }
    }
}
