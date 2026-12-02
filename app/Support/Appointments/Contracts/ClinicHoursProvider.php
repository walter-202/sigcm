<?php

declare(strict_types=1);

namespace App\Support\Appointments\Contracts;

use App\Support\Appointments\SettingsClinicHoursProvider;
use Carbon\CarbonInterface;

/**
 * Fuente del horario de atención de la clínica.
 *
 * La validación de citas (#7) depende de este contrato y no de una tabla
 * concreta: el carril de integración de `booking-slots` puede sustituir la
 * implementación por la del plugin (horarios por médico, por sede y con
 * excepciones) sin tocar el formulario ni las acciones de agenda.
 *
 * Implementación activa: {@see SettingsClinicHoursProvider}.
 */
interface ClinicHoursProvider
{
    /**
     * Indica si el centro atiende en ese día ISO-8601 (1 = lunes, 7 = domingo).
     */
    public function isOpenOn(int $isoWeekday): bool;

    /**
     * Tramos de atención vigentes para ese día, ordenados por hora de apertura.
     *
     * @return list<array{opens_at: string, closes_at: string}>
     */
    public function openingsFor(int $isoWeekday): array;

    /**
     * Comprueba que el momento cae dentro de algún tramo de atención.
     */
    public function covers(CarbonInterface $moment): bool;

    /**
     * Resumen legible para la UI («lun-vie 08:00–12:00, 14:00–19:00»).
     */
    public function summary(): string;
}
