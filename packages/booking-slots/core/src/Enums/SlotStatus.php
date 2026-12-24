<?php

declare(strict_types=1);

namespace BookingSlots\Core\Enums;

/** Estado de un slot. Etiquetas y colores los pone cada UI (por ejemplo booking-slots/filament). */
enum SlotStatus: string
{
    case Available = 'available';
    case Full = 'full';
    case Past = 'past';

    public function isBookable(): bool
    {
        return $this === self::Available;
    }
}
