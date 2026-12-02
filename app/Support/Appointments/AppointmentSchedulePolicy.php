<?php

declare(strict_types=1);

namespace App\Support\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use InvalidArgumentException;

/**
 * Reglas de agenda reutilizables por el formulario de citas y por las acciones
 * de reprogramación/cierre. No depende de Filament: expone métodos que lanzan
 * InvalidArgumentException con mensajes ya traducidos y fabrica closures de
 * validación para los componentes del formulario.
 */
final class AppointmentSchedulePolicy
{
    public function __construct(private readonly ?int $ignoredAppointmentId = null) {}

    public static function for(?Appointment $appointment = null): self
    {
        $id = $appointment?->getKey();

        return new self($id !== null ? (int) $id : null);
    }

    public function timezone(): string
    {
        return (string) config('app.timezone', 'America/La_Paz');
    }

    public function slotMinutes(): int
    {
        return max(5, (int) config('sigcm.appointments.slot_minutes', 30));
    }

    public function toleranceMinutes(): int
    {
        return max(0, (int) config('sigcm.appointments.expiry_grace_minutes', 120));
    }

    public function allowsPastScheduling(): bool
    {
        return (bool) config('sigcm.appointments.allow_past_scheduling', false);
    }

    /**
     * @return array{days: array<int, int>, opens_at: string, closes_at: string}
     */
    public function businessHours(): array
    {
        $days = (array) config('sigcm.appointments.business_hours.days', [1, 2, 3, 4, 5, 6]);

        return [
            'days' => array_values(array_unique(array_map('intval', $days))),
            'opens_at' => (string) config('sigcm.appointments.business_hours.opens_at', '07:00'),
            'closes_at' => (string) config('sigcm.appointments.business_hours.closes_at', '20:00'),
        ];
    }

    public function businessHoursSummary(): string
    {
        $hours = $this->businessHours();
        $names = collect($hours['days'])
            ->map(static fn (int $day): string => (string) __('sigcm.schedule.weekdays_short.'.$day))
            ->implode(', ');

        return __('sigcm.schedule.form.business_hours_summary', [
            'days' => $names,
            'opens' => $hours['opens_at'],
            'closes' => $hours['closes_at'],
        ]);
    }

    public function assertEndsAfterStart(CarbonInterface|string $start, CarbonInterface|string $end): void
    {
        if ($this->toLocal($end)->lessThanOrEqualTo($this->toLocal($start))) {
            throw new InvalidArgumentException(__('sigcm.schedule.errors.start_after_end'));
        }
    }

    public function assertStartIsSchedulable(CarbonInterface|string $start, bool $allowHistorical = false): void
    {
        $start = $this->toLocal($start);

        if (! $allowHistorical && ! $this->allowsPastScheduling() && $start->lessThan($this->now())) {
            throw new InvalidArgumentException(__('sigcm.schedule.errors.start_in_past', [
                'date' => $this->now()->format('d/m/Y H:i'),
            ]));
        }

        $this->assertWithinBusinessHours($start, __('sigcm.fields.starts_at'));
    }

    public function assertEndIsSchedulable(CarbonInterface|string $end): void
    {
        $this->assertWithinBusinessHours($this->toLocal($end), __('sigcm.fields.ends_at'));
    }

    public function assertWithinBusinessHours(CarbonInterface|string $moment, string $fieldLabel): void
    {
        $moment = $this->toLocal($moment);
        $hours = $this->businessHours();

        if (! in_array($moment->isoWeekday(), $hours['days'], true)) {
            throw new InvalidArgumentException(__('sigcm.schedule.errors.not_a_business_day', [
                'field' => mb_strtolower($fieldLabel),
                'days' => $this->businessHoursSummary(),
            ]));
        }

        $opens = $moment->setTimeFromTimeString($hours['opens_at']);
        $closes = $moment->setTimeFromTimeString($hours['closes_at']);

        if ($moment->lessThan($opens) || $moment->greaterThan($closes)) {
            throw new InvalidArgumentException(__('sigcm.schedule.errors.outside_business_hours', [
                'field' => mb_strtolower($fieldLabel),
                'opens' => $hours['opens_at'],
                'closes' => $hours['closes_at'],
            ]));
        }
    }

    public function assertPatientHasNoOverlap(
        int $patientId,
        CarbonInterface|string $start,
        CarbonInterface|string $end
    ): void {
        $start = $this->toLocal($start);
        $end = $this->toLocal($end);

        $hasOverlap = Appointment::query()
            ->where('patient_id', $patientId)
            ->whereIn('status', AppointmentStatus::activeValues())
            ->when(
                $this->ignoredAppointmentId !== null,
                fn ($query) => $query->whereKeyNot($this->ignoredAppointmentId)
            )
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->exists();

        if ($hasOverlap) {
            throw new InvalidArgumentException(__('sigcm.schedule.errors.patient_overlap'));
        }
    }

    /**
     * Regla de validación para el campo de inicio: exige un bloque futuro (salvo
     * carga histórica explícita), dentro del horario de atención y sin choque con
     * otra cita activa del mismo paciente.
     *
     * @param  (Closure(): mixed)|null  $endResolver
     * @return Closure(string, mixed, Closure): void
     */
    public function startValidationRule(?Closure $endResolver = null, ?Closure $patientResolver = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($endResolver, $patientResolver): void {
            if (blank($value)) {
                return;
            }

            try {
                $start = $this->toLocal((string) $value);
                $this->assertStartIsSchedulable($start);

                $end = $endResolver !== null ? $endResolver() : null;
                if (filled($end)) {
                    $this->assertEndsAfterStart($start, (string) $end);
                }

                $patientId = $patientResolver !== null ? $patientResolver() : null;
                if (filled($patientId) && filled($end)) {
                    $this->assertPatientHasNoOverlap((int) $patientId, $start, (string) $end);
                }
            } catch (InvalidArgumentException $exception) {
                $fail($exception->getMessage());
            }
        };
    }

    /**
     * @return Closure(string, mixed, Closure): void
     */
    public function endValidationRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (blank($value)) {
                return;
            }

            try {
                $this->assertEndIsSchedulable((string) $value);
            } catch (InvalidArgumentException $exception) {
                $fail($exception->getMessage());
            }
        };
    }

    public function toLocal(CarbonInterface|string $value): CarbonImmutable
    {
        if ($value instanceof CarbonInterface) {
            return CarbonImmutable::instance($value)->setTimezone($this->timezone());
        }

        return CarbonImmutable::parse($value, $this->timezone());
    }

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone());
    }

    /**
     * Fecha mínima para el selector: ahora mismo en la zona de la clínica.
     * Devuelve `null` cuando se permiten cargas históricas.
     */
    public function minStartDate(): ?CarbonImmutable
    {
        return $this->allowsPastScheduling() ? null : $this->now();
    }
}
