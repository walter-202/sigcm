<?php

declare(strict_types=1);

namespace App\Support\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Scopes\SiteScope;
use BookingSlots\Core\Services\AvailabilityEngine;
use BookingSlots\Core\ValueObjects\TimeRange;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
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

    public function isAvailable(?int $tenantId, string $resourceKey, CarbonInterface $startsAt, CarbonInterface $endsAt): bool
    {
        if ($tenantId === null || ! preg_match('/^doctor:([1-9][0-9]*)$/D', $resourceKey, $matches)) {
            return false;
        }

        $policy = AppointmentSchedulePolicy::for();
        $start = $policy->toLocal($startsAt);
        $end = $policy->toLocal($endsAt);
        if ($start->lte(now()) || $end->lte($start) || ! $start->isSameDay($end)) {
            return false;
        }

        $openings = $policy->clinicHours()->openingsFor($start->isoWeekday());
        if (! collect($openings)->contains(fn (array $hours): bool => $start->format('H:i') >= $hours['opens_at'] && $end->format('H:i:s') <= $hours['closes_at'].':00'
        )) {
            return false;
        }

        $doctorId = (int) $matches[1];
        if (! Doctor::query()->whereKey($doctorId)->where('is_active', true)->whereHas('sites', fn ($sites) => $sites->whereKey($tenantId))->exists()) {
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
