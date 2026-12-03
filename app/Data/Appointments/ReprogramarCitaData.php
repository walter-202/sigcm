<?php

declare(strict_types=1);

namespace App\Data\Appointments;

use Carbon\CarbonInterface;

/**
 * Datos para reprogramar una cita existente.
 *
 * `reason` es obligatorio por decisión de negocio: todo cambio de horario deja
 * historial en `appointment_reschedules` y una entrada con el motivo en
 * `audit_events`.
 */
final readonly class ReprogramarCitaData
{
    public function __construct(
        public CarbonInterface|string $newStart,
        public CarbonInterface|string $newEnd,
        public string $reason,
    ) {}
}
