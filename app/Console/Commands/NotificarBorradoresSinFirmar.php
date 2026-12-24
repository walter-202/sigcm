<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\ClinicalNotifier;
use App\Enums\ConsultationStatus;
use App\Models\MedicalConsultation;
use Illuminate\Console\Command;

/**
 * Envía avisos internos a los médicos cuyos borradores clínicos superan 24 h sin firma (#29).
 */
class NotificarBorradoresSinFirmar extends Command
{
    protected $signature = 'sigcm:notificar-borradores-sin-firmar
        {--hours=24 : Antigüedad mínima en horas del borrador sin firmar}
        {--dry-run : Solo cuenta los borradores pendientes sin enviar notificaciones}';

    protected $description = 'Notifica a los médicos cuando un borrador de consulta lleva más de 24 horas sin firmar';

    public function handle(ClinicalNotifier $notifier): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $cutoff = now()->subHours($hours);

        $query = MedicalConsultation::query()
            ->with(['doctor.user', 'appointment'])
            ->where('status', ConsultationStatus::Draft->value)
            ->where('occurred_at', '<=', $cutoff)
            ->orderBy('occurred_at');

        if ($this->option('dry-run')) {
            $count = (clone $query)->count();
            $this->info("Borradores sin firmar (> {$hours} h): {$count}.");

            return self::SUCCESS;
        }

        $processed = 0;

        foreach ($query->get() as $consultation) {
            $notifier->unsignedDraftOverdue($consultation, $hours);
            $processed++;
        }

        $this->info("Borradores revisados (> {$hours} h): {$processed}.");

        return self::SUCCESS;
    }
}
