<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Appointment;
use App\Support\Appointments\AppointmentScope;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Consulta de citas visibles en una ventana temporal de la agenda.
 */
final class AgendaEventosQuery
{
    /**
     * @return Collection<int, Appointment>
     */
    public function forRange(
        CarbonInterface|string $start,
        CarbonInterface|string $end,
        ?int $doctorId = null,
        ?string $statusFilter = null,
    ): Collection {
        return AppointmentScope::apply(Appointment::query())
            ->with(['patient', 'doctor', 'medicalConsultation'])
            ->when($doctorId !== null, static fn (Builder $query): Builder => $query->where('doctor_id', $doctorId))
            ->when(filled($statusFilter), static fn (Builder $query): Builder => $query->where('status', $statusFilter))
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->orderBy('starts_at')
            ->get();
    }
}
