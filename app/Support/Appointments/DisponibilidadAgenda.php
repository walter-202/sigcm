<?php

declare(strict_types=1);

namespace App\Support\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Scopes\SiteScope;
use App\Support\Settings\SettingsReader;
use App\Support\Sites\ClinicTimezone;
use BookingSlots\Core\Services\AvailabilityEngine;
use BookingSlots\Core\ValueObjects\TimeRange;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Walter\Waitlist\Contracts\SlotAvailabilityChecker;
use Walter\Waitlist\Contracts\SlotCandidateFilter;
use Walter\Waitlist\Models\WaitlistEntry;

final readonly class DisponibilidadAgenda implements SlotAvailabilityChecker, SlotCandidateFilter
{
    public function __construct(private AvailabilityEngine $engine) {}

    /** @param Builder<WaitlistEntry> $candidates */
    public function excludeOccupiedSlots(Builder $candidates): void
    {
        // La ocupación del médico es global, aunque la cola pertenezca a una sede.
        $candidates->whereNotExists(Appointment::withoutGlobalScope(SiteScope::class)
            ->selectRaw('1')
            ->whereIn('appointments.status', AppointmentStatus::activeValues())
            // Mantener doctor_id sin funciones para aprovechar idx_appointments_doctor_interval.
            ->whereRaw("appointments.doctor_id = substring(waitlist_entries.resource_key from '^doctor:([1-9][0-9]{0,17})$')::bigint")
            ->whereColumn('appointments.starts_at', '<', 'waitlist_entries.slot_ends_at')
            ->whereColumn('appointments.ends_at', '>', 'waitlist_entries.slot_starts_at'));
    }

    /** Valida la asignación y el horario dentro de la transacción. PostgreSQL protege los solapes concurrentes. */
    public function ensureBookable(int $doctorId, ?int $siteId, CarbonInterface|string $startsAt, CarbonInterface|string $endsAt): void
    {
        DoctorSiteAssignment::ensure($doctorId, $siteId);
        $policy = AppointmentSchedulePolicy::for();

        if ($siteId === null || ! $this->fitsSchedule($doctorId, $siteId, $policy->toLocal($startsAt), $policy->toLocal($endsAt))) {
            throw new InvalidArgumentException(__('ajustes.agenda.unavailable'));
        }
    }

    private function fitsSchedule(int $doctorId, int $siteId, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        $timezone = app(ClinicTimezone::class)->forSite($siteId);
        $start = $start->setTimezone($timezone);
        $end = $end->setTimezone($timezone);
        if ($end->lte($start) || ! $start->isSameDay($end)) {
            return false;
        }

        // Ambos extremos deben caber en un mismo tramo, sin atravesar recesos.
        $within = static fn (array $hours): bool => $start->format('H:i') >= substr($hours['opens_at'], 0, 5)
            && $end->format('H:i:s') <= substr($hours['closes_at'], 0, 5).':00';
        $openings = AppointmentSchedulePolicy::for()->clinicHours()->openingsFor($start->isoWeekday());
        if (! collect($openings)->contains($within)) {
            return false;
        }

        $rules = app(SettingsReader::class)->availabilityRules();
        $windows = collect($rules['doctor_windows'])->where('site_id', $siteId)->where('doctor_id', $doctorId);
        if ($windows->isNotEmpty() && ! $windows->where('weekday', $start->isoWeekday())->contains($within)) {
            return false;
        }

        foreach ($rules['closures'] as $closure) {
            if ($closure['date'] !== $start->toDateString()
                || (filled($closure['site_id'] ?? null) && (int) $closure['site_id'] !== $siteId)
                || (filled($closure['doctor_id'] ?? null) && (int) $closure['doctor_id'] !== $doctorId)) {
                continue;
            }

            if (blank($closure['opens_at'] ?? null) || blank($closure['closes_at'] ?? null)) {
                return false;
            }

            $blocked = TimeRange::fromLocal($closure['date'], substr($closure['opens_at'], 0, 5), substr($closure['closes_at'], 0, 5), $timezone);
            if ($blocked->overlaps(new TimeRange($start, $end))) {
                return false;
            }
        }

        return true;
    }

    public function isAvailable(?int $tenantId, string $resourceKey, CarbonInterface $startsAt, CarbonInterface $endsAt): bool
    {
        if ($tenantId === null || ! preg_match('/^doctor:([1-9][0-9]*)$/D', $resourceKey, $matches)) {
            return false;
        }

        $policy = AppointmentSchedulePolicy::for();
        $start = $policy->toLocal($startsAt);
        $end = $policy->toLocal($endsAt);
        $doctorId = (int) $matches[1];
        if ($start->lte(now()) || ! $this->fitsSchedule($doctorId, $tenantId, $start, $end)) {
            return false;
        }

        if (! DoctorSiteAssignment::options(Doctor::query(), $tenantId)->whereKey($doctorId)->exists()) {
            return false;
        }

        // El médico no puede atender simultáneamente en dos sedes. Solo se leen intervalos.
        $occupied = Appointment::withoutGlobalScope(SiteScope::class)
            ->where('doctor_id', $doctorId)
            ->whereIn('status', AppointmentStatus::activeValues())
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->get(['starts_at', 'ends_at'])
            ->map(fn (Appointment $appointment): TimeRange => new TimeRange(
                $appointment->starts_at->toImmutable(), $appointment->ends_at->toImmutable(),
            ))->values()->all();

        return $this->engine->assess(new TimeRange($start, $end), $occupied, $policy->now())->isBookable();
    }
}
