<?php

declare(strict_types=1);

namespace App\Support\Appointments;

use App\Enums\AppointmentStatus;
use App\Exceptions\Domain\TransicionNoPermitida;
use App\Models\Appointment;
use Illuminate\Support\Facades\DB;

/**
 * Transición de estado transaccional de una cita.
 *
 * Bloquea la fila con `lockForUpdate`, publica el actor para los triggers de
 * auditoría (`app.current_user_id`, admite NULL para el cierre automático),
 * valida la transición con {@see AppointmentStatusPolicy} y guarda.
 *
 * Vive en un trait para que cada Action abra su propio `DB::transaction`: un
 * rechazo del trigger no debe dejar la conexión abortada (25P02), y las
 * escrituras adicionales (motivo, bitácora) entran en la misma transacción.
 */
trait TransitionsAppointmentStatus
{
    /**
     * @param  list<AppointmentStatus>  $allowedFrom
     */
    private function transitionTo(
        Appointment $appointment,
        AppointmentStatus $target,
        array $allowedFrom,
        ?int $actorUserId,
    ): Appointment {
        return $this->inTransaction(function () use ($appointment, $target, $allowedFrom): Appointment {
            $locked = $this->lockAndAssert($appointment, $target, $allowedFrom);
            $locked->forceFill(['status' => $target])->save();

            return $locked->refresh();
        }, $actorUserId);
    }

    /**
     * Ejecuta un bloque con el actor publicado y la cita bloqueada y validada.
     *
     * @template TReturn
     *
     * @param  list<AppointmentStatus>  $allowedFrom
     * @param  callable(Appointment): TReturn  $callback
     * @return TReturn
     */
    private function transitionWith(
        Appointment $appointment,
        AppointmentStatus $target,
        array $allowedFrom,
        ?int $actorUserId,
        callable $callback,
    ): mixed {
        return $this->inTransaction(function () use ($appointment, $target, $allowedFrom, $callback): mixed {
            $locked = $this->lockAndAssert($appointment, $target, $allowedFrom);
            $locked->forceFill(['status' => $target])->save();

            return $callback($locked);
        }, $actorUserId);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function inTransaction(callable $callback, ?int $actorUserId): mixed
    {
        return DB::transaction(function () use ($callback, $actorUserId): mixed {
            $this->bindActor($actorUserId);

            return $callback();
        });
    }

    /**
     * @param  list<AppointmentStatus>  $allowedFrom
     */
    private function lockAndAssert(
        Appointment $appointment,
        AppointmentStatus $target,
        array $allowedFrom,
    ): Appointment {
        $locked = Appointment::query()->whereKey($appointment->getKey())->lockForUpdate()->firstOrFail();
        $current = $locked->currentStatus();

        if (! in_array($current, $allowedFrom, true)) {
            throw new TransicionNoPermitida(__('dominio.transicion_no_permitida', [
                'from' => $current->getLabel(),
                'to' => $target->getLabel(),
            ]));
        }

        return $locked;
    }

    private function bindActor(?int $actorUserId): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(
            "SELECT set_config('app.current_user_id', ?, true)",
            [$actorUserId === null ? '' : (string) $actorUserId],
        );
    }
}
