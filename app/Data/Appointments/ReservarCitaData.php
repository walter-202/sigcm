<?php

declare(strict_types=1);

namespace App\Data\Appointments;

use App\Enums\AppointmentStatus;
use Carbon\CarbonInterface;

/**
 * Datos para reservar una cita nueva.
 *
 * Las horas llegan tal como las escribe la persona (o el calendario). La Action
 * las interpreta en la zona de la clínica y valida pasado, horario de atención y
 * solape antes de insertar.
 *
 * `status` solo admite los estados agendables (`Pending` o `Confirmed`): una
 * cita no nace atendida ni cerrada.
 *
 * `siteId` es la sede en la que se agenda. Si no se indica, la Action usa la
 * sede actual de la sesión.
 *
 * `serviceId` es el servicio de la cita: si viene, la cita nace con su cobro y
 * el precio vigente de la sede congelado, igual que desde la página de alta.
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
        public AppointmentStatus $status = AppointmentStatus::Pending,
        public ?int $siteId = null,
        public ?int $serviceId = null,
    ) {}
}
