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
use Walter\Waitlist\Contracts\SlotAvailabilityChecker;

final readonly class DisponibilidadAgenda implements SlotAvailabilityChecker
{
    public function __construct(private AvailabilityEngine $engine) {}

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
