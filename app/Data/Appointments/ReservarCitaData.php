<?php

declare(strict_types=1);

namespace App\Data\Appointments;

use Carbon\CarbonInterface;

/**
 * Datos para reservar una cita nueva.
 *
 * Las horas llegan tal como las escribe la persona (o el calendario). La Action
 * las interpreta en la zona de la clínica y valida pasado, horario de atención y
 * solape antes de insertar.
 */
final readonly class ReservarCitaData
{
    public function __construct(
        public int $patientId,
        public int $doctorId,
        public CarbonInterface|string $startsAt,
        public CarbonInterface|string $endsAt,
        public ?int $createdByUserId = null,
        public ?string $reason = null,
    ) {}
}
