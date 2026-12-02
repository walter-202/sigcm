<?php

declare(strict_types=1);

namespace BookingSlots\Core\Data;

use InvalidArgumentException;

/**
 * Horario semanal de un recurso agendable dentro de un ámbito.
 * - resourceId: médico (sigcm), servicio (clinic), consultorio, examinador...
 * - scopeId: sede (sigcm), clínica/tenant (clinic) o null si no aplica.
 * - capacity: turnos simultáneos (1 = un paciente por slot; clinic usa "asientos").
 * Horas locales 'H:i'; día ISO 1 = lunes ... 7 = domingo.
 */
final readonly class ScheduleRule
{
    public function __construct(
        public int|string $resourceId,
        public int|string|null $scopeId,
        public int $dayOfWeek,
        public string $startTime,
        public string $endTime,
        public ?int $slotMinutes = null,
        public int $capacity = 1,
        public ?string $validFrom = null,
        public ?string $validUntil = null,
    ) {
        if ($dayOfWeek < 1 || $dayOfWeek > 7) {
            throw new InvalidArgumentException('El día de la semana debe estar entre 1 (lunes) y 7 (domingo).');
        }

        if (! preg_match('/^\d{2}:\d{2}$/', $startTime) || ! preg_match('/^\d{2}:\d{2}$/', $endTime) || $endTime <= $startTime) {
            throw new InvalidArgumentException('El horario debe tener formato H:i y la hora de fin debe ser posterior a la de inicio.');
        }

        if ($capacity < 1) {
            throw new InvalidArgumentException('La capacidad debe ser al menos 1.');
        }
    }

    public function appliesOn(string $date, int $isoDayOfWeek): bool
    {
        return $this->dayOfWeek === $isoDayOfWeek
            && ($this->validFrom === null || $date >= $this->validFrom)
            && ($this->validUntil === null || $date <= $this->validUntil);
    }
}
