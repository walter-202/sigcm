<?php

declare(strict_types=1);

namespace BookingSlots\Core\Contracts;

use Throwable;

/** Detector por defecto: ninguna excepción se trata como conflicto. */
final class NeverConflicts implements ConflictDetector
{
    public function isConflict(Throwable $e): bool
    {
        return false;
    }
}
