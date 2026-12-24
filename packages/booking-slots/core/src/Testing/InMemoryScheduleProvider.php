<?php

declare(strict_types=1);

namespace BookingSlots\Core\Testing;

use BookingSlots\Core\Contracts\ScheduleProvider;
use BookingSlots\Core\Data\ScheduleRule;

/** Para pruebas de las apps que consumen el paquete. */
final class InMemoryScheduleProvider implements ScheduleProvider
{
    /** @param list<ScheduleRule> $rules */
    public function __construct(private array $rules = []) {}

    public function rulesFor(int|string $resourceId, int|string|null $scopeId): array
    {
        return array_values(array_filter($this->rules, fn (ScheduleRule $r): bool => $r->resourceId === $resourceId && $r->scopeId === $scopeId));
    }
}
