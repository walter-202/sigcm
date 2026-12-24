<?php

declare(strict_types=1);

namespace BookingSlots\Core\Contracts;

use Throwable;

/**
 * Reconoce el error de almacenamiento que significa "otro tomó ese turno" (por ejemplo
 * SQLSTATE 23P01 de un EXCLUDE gist en PostgreSQL, o un UNIQUE en MySQL). Lo implementa cada app.
 */
interface ConflictDetector
{
    public function isConflict(Throwable $e): bool;
}
