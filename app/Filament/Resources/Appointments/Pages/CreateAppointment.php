<?php

namespace App\Filament\Resources\Appointments\Pages;

use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Support\Appointments\AppointmentSchedulePolicy;
use App\Support\Database\PostgresErrorTranslator;
use App\Support\Sites\CurrentSite;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CreateAppointment extends CreateRecord
{
    protected static string $resource = AppointmentResource::class;

    /**
     * Una cita nueva nace pendiente o confirmada aunque el estado llegue
     * manipulado desde el cliente, y siempre pasa por las reglas de agenda.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by_user_id'] = Auth::id();

        $this->assertExplicitSite($data);

        $status = $data['status'] ?? AppointmentStatus::Pending->value;
        $status = $status instanceof AppointmentStatus ? $status : AppointmentStatus::tryFrom((string) $status);

        if ($status === null || ! in_array($status, AppointmentStatus::schedulableCases(), true)) {
            $status = AppointmentStatus::Pending;
        }

        $data['status'] = $status->value;

        $this->assertSchedulable($data);

        return $data;
    }

    /**
     * Defensa en servidor: si el usuario puede operar en varias sedes y no hay
     * una elegida en la sesión, la sede debe venir explícita. Sin esto, el
     * modelo cae a la primera sede y la cita nacería en la sede —y con el
     * precio— equivocados sin que nadie lo note.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function assertExplicitSite(array $data): void
    {
        $user = Auth::user();

        if ($user === null || app(CurrentSite::class)->id() !== null) {
            return;
        }

        if (app(CurrentSite::class)->availableFor($user)->count() <= 1) {
            return;
        }

        if (blank($data['site_id'] ?? null)) {
            throw ValidationException::withMessages([
                'data.site_id' => __('sedes.errors.site_required'),
            ]);
        }
    }

    /**
     * Defensa en servidor: aunque Livewire reciba datos manipulados, la cita no
     * se crea en el pasado, fuera de horario, con inactivos ni con solape.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function assertSchedulable(array $data): void
    {
        $policy = AppointmentSchedulePolicy::for();

        try {
            $policy->assertStartIsSchedulable((string) $data['starts_at']);
            $policy->assertEndsAfterStart((string) $data['starts_at'], (string) $data['ends_at']);
            $policy->assertEndIsSchedulable((string) $data['ends_at']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['data.starts_at' => $exception->getMessage()]);
        }

        $patient = Patient::query()->find($data['patient_id'] ?? null);
        $doctor = Doctor::query()->find($data['doctor_id'] ?? null);

        if (! $patient instanceof Patient || ! (bool) $patient->getAttribute('is_active')) {
            throw ValidationException::withMessages([
                'data.patient_id' => __('sigcm.schedule.errors.patient_inactive'),
            ]);
        }

        if (! $doctor instanceof Doctor || ! (bool) $doctor->getAttribute('is_active')) {
            throw ValidationException::withMessages([
                'data.doctor_id' => __('sigcm.schedule.errors.doctor_inactive'),
            ]);
        }

        try {
            $policy->assertPatientHasNoOverlap((int) $patient->id, (string) $data['starts_at'], (string) $data['ends_at']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['data.starts_at' => $exception->getMessage()]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            // La cita y su cobro nacen juntos: si el cobro falla, la cita
            // tampoco se guarda (#38).
            return DB::transaction(function () use ($data): Model {
                $appointment = parent::handleRecordCreation($data);

                // #38: la cita nace con su cobro y el precio vigente congelado.
                if ($appointment instanceof Appointment) {
                    $charge = app(SincronizarCobroDeCita::class)->execute($appointment);

                    // El aviso distingue «elegiste un servicio sin precio» de
                    // «cita sin servicio»: antes culpaba al precio aunque no
                    // hubiera servicio elegido (P0-C).
                    if ($charge === null) {
                        Notification::make()
                            ->title(__('caja.messages.charge_not_created'))
                            ->body($appointment->getAttribute('service_id') === null
                                ? __('caja.messages.charge_not_created_no_service')
                                : __('caja.messages.charge_not_created_no_price'))
                            ->warning()
                            ->send();
                    }
                }

                return $appointment;
            });
        } catch (QueryException $exception) {
            Notification::make()
                ->title('Error de integridad en agenda')
                ->body(app(PostgresErrorTranslator::class)->message($exception))
                ->danger()
                ->persistent()
                ->send();

            $this->halt();
            throw $exception;
        }
    }
}
