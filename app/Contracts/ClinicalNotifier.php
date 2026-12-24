<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Appointment;
use App\Models\DiagnosticReport;
use App\Models\MedicalConsultation;
use Carbon\CarbonInterface;

/**
 * Contrato de notificaciones internas operativas (#29).
 *
 * Desacopla `App\Actions` y comandos de consola de la capa Filament para
 * mantener intacta la frontera arquitectónica y habilitar futuros canales
 * (correo, WhatsApp) sin tocar las acciones de negocio.
 */
interface ClinicalNotifier
{
    public function patientCheckedIn(Appointment $appointment, ?int $actorUserId = null): void;

    public function appointmentCreated(Appointment $appointment, ?int $actorUserId = null): void;

    public function appointmentRescheduled(
        Appointment $appointment,
        CarbonInterface $previousStart,
        ?int $actorUserId = null,
    ): void;

    public function appointmentCancelled(Appointment $appointment, ?int $actorUserId = null): void;

    public function appointmentExpired(Appointment $appointment): void;

    public function unsignedDraftOverdue(MedicalConsultation $consultation, int $hours = 24): void;

    public function diagnosticReportRegistered(DiagnosticReport $report): void;
}
