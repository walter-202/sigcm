<?php

declare(strict_types=1);

namespace BookingSlots\Core\Exceptions;

use BookingSlots\Core\Data\Slot;
use DomainException;
use Throwable;

final class SlotNotAvailable extends DomainException
{
    /** @param list<Slot> $suggestions */
    public function __construct(string $message, public readonly array $suggestions = [], ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** @param list<Slot> $suggestions */
    public static function withSuggestions(string $reason, array $suggestions, string $timezone, ?Throwable $previous = null): self
    {
        if ($suggestions === []) {
            return new self("{$reason} No hay horarios libres en los próximos días.", [], $previous);
        }

        $labels = array_map(
            static fn (Slot $slot): string => $slot->range->start->setTimezone($timezone)->format('d/m/Y H:i'),
            $suggestions,
        );

        return new self("{$reason} Próximos horarios libres: ".implode(', ', $labels).'.', $suggestions, $previous);
    }
}
