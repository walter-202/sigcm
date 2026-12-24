<?php

declare(strict_types=1);

namespace Walter\Waitlist\Support;

use Carbon\CarbonInterface;
use Walter\Waitlist\Contracts\SlotAvailabilityChecker;

/**
 * Implementación por defecto cuando la app anfitriona valida disponibilidad externamente.
 */
final class AlwaysAvailableChecker implements SlotAvailabilityChecker
{
    public function isAvailable(
        ?int $tenantId,
        string $resourceKey,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
    ): bool {
        return true;
    }
}
