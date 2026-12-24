<?php

declare(strict_types=1);

namespace Walter\Waitlist\Contracts;

use Carbon\CarbonInterface;

/**
 * Contrato que la aplicación anfitriona implementa para informar si una franja tiene cupo libre.
 */
interface SlotAvailabilityChecker
{
    public function isAvailable(
        ?int $tenantId,
        string $resourceKey,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
    ): bool;
}
