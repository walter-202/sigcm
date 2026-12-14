<?php

declare(strict_types=1);

namespace App\Queries;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\User;
use App\Support\Sites\ClinicTimezone;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lecturas operativas del mostrador diario de recepción (#19).
 */
final class RecepcionHoyQuery
{
    /** @var list<string> */
    private const array ALLOWED_ROLES = ['recepcion', 'admin_sede', 'super_admin'];

    public function canAccess(?User $user): bool
    {
        return $user instanceof User
            && $user->hasAnyRole(self::ALLOWED_ROLES)
            && $user->can('viewAny', Appointment::class);
    }

    /**
     * Citas del día actual en la sede vigente (`SiteScope`), ordenadas por
     * llegada en sala primero y luego por hora programada.
     *
     * @return Builder<Appointment>
     */
    public function todayAppointments(): Builder
    {
        [$dayStart, $dayEnd] = $this->utcTodayBounds();

        return Appointment::query()
            ->with([
                'patient.allergies' => static fn (HasMany $query): HasMany => $query
                    ->where('clinical_status', 'active')
                    ->orderBy('id'),
                'doctor',
                'medicalConsultation',
                'charge',
            ])
            ->whereBetween('starts_at', [$dayStart, $dayEnd])
            ->orderByRaw("CASE status WHEN 'checked_in' THEN 1 WHEN 'confirmed' THEN 2 WHEN 'pending' THEN 3 ELSE 4 END ASC")
            ->orderByRaw("CASE WHEN status = 'checked_in' THEN updated_at ELSE starts_at END ASC");
    }

    public function checkedInCountToday(): int
    {
        [$dayStart, $dayEnd] = $this->utcTodayBounds();

        return Appointment::query()
            ->whereBetween('starts_at', [$dayStart, $dayEnd])
            ->where('status', AppointmentStatus::CheckedIn->value)
            ->count();
    }

    public function expiredCountToday(): int
    {
        [$dayStart, $dayEnd] = $this->utcTodayBounds();

        return Appointment::query()
            ->whereBetween('starts_at', [$dayStart, $dayEnd])
            ->where('status', AppointmentStatus::Expired->value)
            ->count();
    }

    public function waitMinutes(Appointment $appointment): ?int
    {
        if ($appointment->currentStatus() !== AppointmentStatus::CheckedIn) {
            return null;
        }

        $checkedInAt = $appointment->getAttribute('updated_at');

        if (! $checkedInAt instanceof CarbonInterface) {
            return null;
        }

        return (int) floor(max(0.0, (float) $checkedInAt->diffInMinutes(now())));
    }

    /**
     * Sustancias de alergias activas del paciente (solo lectura, decisión D4).
     *
     * @return list<string>
     */
    public function activeAllergyLabels(Appointment $appointment): array
    {
        $patient = $appointment->patient;

        if (! $patient instanceof Patient) {
            return [];
        }

        return $patient->allergies
            ->where('clinical_status', 'active')
            ->map(static function (PatientAllergy $allergy): string {
                $substance = (string) $allergy->getAttribute('substance');
                $severity = $allergy->getAttribute('severity');

                return filled($severity)
                    ? "{$substance} (".__("enums.allergy_severity.{$severity}").')'
                    : $substance;
            })
            ->values()
            ->all();
    }

    public function patientMetaLine(Appointment $appointment): string
    {
        $patient = $appointment->patient;

        if (! $patient instanceof Patient) {
            return '';
        }

        $parts = [];

        if (filled($patient->document_number)) {
            $doc = filled($patient->document_type)
                ? "{$patient->document_type}-{$patient->document_number}"
                : (string) $patient->document_number;
            $parts[] = $doc;
        }

        if ($patient->age !== null) {
            $parts[] = (string) __('sigcm.patients.years_old', ['age' => $patient->age]);
        }

        if (filled($patient->phone)) {
            $parts[] = (string) $patient->phone;
        }

        return implode(' · ', $parts);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function utcTodayBounds(): array
    {
        $localNow = app(ClinicTimezone::class)->now();

        return [
            $localNow->startOfDay()->setTimezone('UTC'),
            $localNow->endOfDay()->setTimezone('UTC'),
        ];
    }
}
