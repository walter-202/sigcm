<?php

declare(strict_types=1);

namespace BookingSlots\Core\Enums;

enum ExceptionKind: string
{
    /** Feriado, ausencia o cierre (día completo o rango horario). */
    case Closed = 'closed';

    /** Atención extra fuera del horario semanal. */
    case ExtraOpening = 'extra_opening';
}
