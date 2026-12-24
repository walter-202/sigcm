<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\ClinicalNotifier;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Support\Appointments\AppointmentSchedulePolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cierra las citas que quedaron abiertas más allá de la tolerancia configurada.
 *
 * Una cita `pending`, `confirmed` o `checked_in` cuyo `ends_at` más la tolerancia
 * ya pasó deja de ocupar la agenda y pasa a `expired`. El cambio lo registra el
 * trigger de auditoría de `appointments` con actor nulo (proceso del sistema),
 * sin atribuirlo al usuario que creó la cita.
 */
class CerrarCitasVencidas extends Command
{
    protected $signature = 'sigcm:cerrar-citas-vencidas
        {--dry-run : Solo lista las citas que vencerían, sin modificar nada}';

    protected $description = 'Marca como vencidas las citas activas que superaron la tolerancia configurada';

    public function handle(AppointmentSchedulePolicy $policy, ClinicalNotifier $notifier): int
    {
        $now = $policy->now();
        $graceMinutes = $policy->toleranceMinutes();
        $threshold = $now->subMinutes($graceMinutes);

        $query = Appointment::query()
            ->whereIn('status', AppointmentStatus::activeValues())
            ->where('ends_at', '<=', $threshold)
            ->orderBy('ends_at');

        if ($this->option('dry-run')) {
            $count = (clone $query)->count();
            $this->info("Citas por vencer: {$count} (tolerancia {$graceMinutes} min).");

            return self::SUCCESS;
        }

        $expired = 0;

        foreach ($query->pluck('id') as $appointmentId) {
            try {
                $expiredAppointment = DB::transaction(function () use ($appointmentId, $threshold): ?Appointment {
                    // El vencimiento es un proceso del sistema: que la bitácora no lo
                    // atribuya al usuario que creó la cita.
                    DB::statement("SELECT set_config('app.system_actor', '1', true)");

                    $appointment = Appointment::query()->lockForUpdate()->find((int) $appointmentId);

                    if (! $appointment instanceof Appointment) {
                        return null;
                    }

                    if (! $appointment->currentStatus()->isActive() || $appointment->endMoment()->greaterThan($threshold)) {
                        return null;
                    }

                    $appointment->forceFill(['status' => AppointmentStatus::Expired])->save();

                    return $appointment->refresh();
                });

                if ($expiredAppointment instanceof Appointment) {
                    rescue(fn () => $notifier->appointmentExpired($expiredAppointment));
                    $expired++;
                }
            } catch (Throwable $exception) {
                $this->warn("No se pudo vencer la cita #{$appointmentId}: {$exception->getMessage()}");
            }
        }

        $this->info("Citas marcadas como vencidas: {$expired} (tolerancia {$graceMinutes} min).");

        return self::SUCCESS;
    }
}
