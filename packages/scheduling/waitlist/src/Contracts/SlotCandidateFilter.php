<?php

declare(strict_types=1);

namespace Walter\Waitlist\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Walter\Waitlist\Models\WaitlistEntry;

/**
 * Filtro opcional para descartar en lote franjas ocupadas. La decisión
 * definitiva de ofrecer sigue en isAvailable() bajo el bloqueo de la cola.
 */
interface SlotCandidateFilter
{
    /** @param Builder<WaitlistEntry> $candidates */
    public function excludeOccupiedSlots(Builder $candidates): void;
}
