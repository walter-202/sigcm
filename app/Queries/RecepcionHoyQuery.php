<?php

declare(strict_types=1);

namespace App\Queries;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\User;
use App\Support\Sites\ClinicTimezone;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lecturas operativas del mostrador diario de recepción (#19).
 */
final class RecepcionHoyQuery
{
    public function canAccess(?User $user): bool
    {
        return $user instanceof User
            && $user->can('View:RecepcionHoy')
            && $user->can('viewAny', Appointment::class);
    }

    /**
     * Citas del día actual en la sede vigente (`SiteScope`).
     *
     * @return Builder<Appointment>
     */
    public function todayAppointments(): Builder
    {
        [$dayStart, $dayEnd] = app(ClinicTimezone::class)->todayBounds();

        return Appointment::query()
            ->with([
                'patient.allergies' => static fn (HasMany $query): HasMany => $query
                    ->where('clinical_status', 'active')
                    ->orderBy('id'),
                'doctor',
                'medicalConsultation',
                'charge',
            ])
            ->where('starts_at', '>=', $dayStart)
            ->where('starts_at', '<', $dayEnd);
    }

    /**
     * Orden de atención dentro de cada grupo de médico o de la lista sin agrupar.
     *
     * @param  Builder<Appointment>  $query
     * @return Builder<Appointment>
     */
    public function orderByArrival(Builder $query, bool $grouped): Builder
    {
        if ($grouped) {
            $query->orderBy('doctor_id');
        }

        return $query
            ->orderByRaw("CASE status WHEN 'checked_in' THEN 1 WHEN 'confirmed' THEN 2 WHEN 'pending' THEN 3 ELSE 4 END ASC")
            ->orderByRaw("CASE WHEN status = 'checked_in' THEN updated_at ELSE starts_at END ASC");
    }

    /** @return array{in_room:int,expired:int} */
    public function countsToday(): array
    {
        [$start, $end] = app(ClinicTimezone::class)->todayBounds();
        $counts = Appointment::query()
            ->where('starts_at', '>=', $start)
            ->where('starts_at', '<', $end)
            ->whereIn('status', [AppointmentStatus::CheckedIn->value, AppointmentStatus::Expired->value])
            ->groupBy('status')->toBase()->selectRaw('status, count(*) as total')->pluck('total', 'status');

        return [
            'in_room' => (int) $counts->get(AppointmentStatus::CheckedIn->value, 0),
            'expired' => (int) $counts->get(AppointmentStatus::Expired->value, 0),
        ];
    }

    public function checkedInCountToday(): int
    {
        [$dayStart, $dayEnd] = app(ClinicTimezone::class)->todayBounds();

        return Appointment::query()
            ->where('starts_at', '>=', $dayStart)
            ->where('starts_at', '<', $dayEnd)
            ->where('status', AppointmentStatus::CheckedIn->value)
            ->count();
    }

    public function expiredCountToday(): int
    {
        [$dayStart, $dayEnd] = app(ClinicTimezone::class)->todayBounds();

        return Appointment::query()
            ->where('starts_at', '>=', $dayStart)
            ->where('starts_at', '<', $dayEnd)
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
}
