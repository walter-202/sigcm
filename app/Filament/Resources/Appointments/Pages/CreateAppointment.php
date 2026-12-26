<?php

namespace App\Filament\Resources\Appointments\Pages;

use App\Actions\Appointments\CrearCitaConCobro;
use App\Actions\Appointments\ListaDeEspera;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Support\Appointments\AppointmentSchedulePolicy;
use App\Support\Appointments\DisponibilidadAgenda;
use App\Support\Database\PostgresErrorTranslator;
use App\Support\Sites\CurrentSite;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Walter\Waitlist\Exceptions\WaitlistException;

class CreateAppointment extends CreateRecord
{
    protected static string $resource = AppointmentResource::class;

    #[Locked]
    public ?int $waitlistId = null;

    public function canCreateAnother(): bool
    {
        return $this->waitlistId === null && parent::canCreateAnother();
    }

    protected function fillForm(): void
    {
        parent::fillForm();

        if (request()->has('waitlist')) {
            $this->waitlistId = request()->integer('waitlist');
            $offer = app(ListaDeEspera::class)->datosOferta(Auth::user(), $this->waitlistId);
            $this->form->fill(array_replace($this->data ?? [], $offer));
        }
    }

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

        if ($this->waitlistId !== null) {
            // El turno pudo vencer o cambiar de sede mientras el formulario estaba abierto.
            try {
                $offer = app(ListaDeEspera::class)->datosOferta(Auth::user(), $this->waitlistId);
            } catch (ModelNotFoundException|HttpException) {
                throw ValidationException::withMessages(['data.starts_at' => __('espera.changed')]);
            }

            if ((int) $data['patient_id'] !== $offer['patient_id'] || (int) $data['doctor_id'] !== $offer['doctor_id']
                || ! AppointmentSchedulePolicy::for()->toLocal($data['starts_at'])->eq($offer['starts_at'])
                || ! AppointmentSchedulePolicy::for()->toLocal($data['ends_at'])->eq($offer['ends_at'])) {
                throw ValidationException::withMessages(['data.starts_at' => __('espera.mismatch')]);
            }
            $data['site_id'] = $offer['site_id'];
        }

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

        if ($user === null) {
            return;
        }

        $currentSite = app(CurrentSite::class);
        $allowedSiteIds = $currentSite->availableFor($user)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if (filled($data['site_id'] ?? null)) {
            if (! in_array((int) $data['site_id'], $allowedSiteIds, true)) {
                throw ValidationException::withMessages([
                    'data.site_id' => __('sedes.errors.site_not_allowed'),
                ]);
            }

            return;
        }

        if ($currentSite->id() !== null) {
            return;
        }

        if (count($allowedSiteIds) <= 1) {
            return;
        }

        throw ValidationException::withMessages([
            'data.site_id' => __('sedes.errors.site_required'),
        ]);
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
            $result = app(CrearCitaConCobro::class)->handle(
                function () use ($data): Model {
                    $siteId = isset($data['site_id']) ? (int) $data['site_id'] : app(CurrentSite::class)->resolveId();
                    try {
                        app(DisponibilidadAgenda::class)->ensureBookable((int) $data['doctor_id'], $siteId, $data['starts_at'], $data['ends_at']);
                    } catch (InvalidArgumentException $exception) {
                        throw ValidationException::withMessages(['data.doctor_id' => $exception->getMessage()]);
                    }

                    return parent::handleRecordCreation($data);
                },
                doctorId: (int) $data['doctor_id'],
                patientId: (int) $data['patient_id'],
                waitlistId: $this->waitlistId,
            );
            $appointment = $result['appointment'];
            $charge = $result['charge'];

            // El aviso distingue «elegiste un servicio sin precio» de
            // «cita sin servicio»: antes culpaba al precio aunque no
            // hubiera servicio elegido (P0-C).
            if ($appointment instanceof Appointment && $charge === null) {
                Notification::make()
                    ->title(__('caja.messages.charge_not_created'))
                    ->body($appointment->getAttribute('service_id') === null
                        ? __('caja.messages.charge_not_created_no_service')
                        : __('caja.messages.charge_not_created_no_price'))
                    ->warning()
                    ->send();
            }

            return $appointment;
        } catch (WaitlistException) {
            throw ValidationException::withMessages(['data.starts_at' => __('espera.changed')]);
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
