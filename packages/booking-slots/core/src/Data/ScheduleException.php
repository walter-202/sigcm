<?php

declare(strict_types=1);

namespace BookingSlots\Core\Data;

use BookingSlots\Core\Enums\ExceptionKind;
use BookingSlots\Core\Enums\ExceptionScope;
use InvalidArgumentException;

/**
 * Feriado, ausencia o atención extra. Rango de fechas inclusivo (dateTo opcional).
 * Sin horas = todo el día. Horas locales del ámbito.
 */
final readonly class ScheduleException
{
    public string $dateTo;

    public function __construct(
        public ExceptionScope $scope,
        public ExceptionKind $kind,
        public string $date,
        ?string $dateTo = null,
        public int|string|null $scopeId = null,
        public int|string|null $resourceId = null,
        public ?string $startTime = null,
        public ?string $endTime = null,
        public ?string $reason = null,
    ) {
        $this->dateTo = $dateTo ?? $date;

        if ($this->dateTo < $date) {
            throw new InvalidArgumentException('La fecha final de la excepción no puede ser anterior a la inicial.');
        }

        if ($scope === ExceptionScope::Scope && $scopeId === null) {
            throw new InvalidArgumentException('Una excepción de ámbito necesita scopeId.');
        }

        if ($scope === ExceptionScope::Resource && $resourceId === null) {
            throw new InvalidArgumentException('Una excepción de recurso necesita resourceId.');
        }

        if (($startTime === null) !== ($endTime === null)) {
            throw new InvalidArgumentException('Una excepción parcial necesita hora de inicio y de fin.');
        }

        if ($kind === ExceptionKind::ExtraOpening && $startTime === null) {
            throw new InvalidArgumentException('Una atención extra necesita rango horario.');
        }
    }

    public function isAllDay(): bool
    {
        return $this->startTime === null;
    }

    public function appliesTo(int|string $resourceId, int|string|null $scopeId, string $date): bool
    {
        if ($date < $this->date || $date > $this->dateTo) {
            return false;
        }

        return match ($this->scope) {
            ExceptionScope::Global => true,
            ExceptionScope::Scope => $this->scopeId === $scopeId,
            ExceptionScope::Resource => $this->resourceId === $resourceId && ($this->scopeId === null || $this->scopeId === $scopeId),
        };
    }
}
