<?php

declare(strict_types=1);

namespace App\Support\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use InvalidArgumentException;

/**
 * Flujo de estados de una cita. El formulario genérico de Crear/Editar no puede
 * mover el estado: solo las acciones explícitas del flujo lo hacen, y una cita
 * terminal únicamente se corrige desde `correctionsMap()`.
 */
final class AppointmentStatusPolicy
{
    /**
     * @return array<int, AppointmentStatus>
     */
    public function allowedTransitionsFrom(AppointmentStatus $status): array
    {
        return match ($status) {
            AppointmentStatus::Pending => [AppointmentStatus::Confirmed, AppointmentStatus::CheckedIn, AppointmentStatus::Cancelled, AppointmentStatus::NoShow],
            AppointmentStatus::Confirmed => [AppointmentStatus::CheckedIn, AppointmentStatus::Cancelled, AppointmentStatus::NoShow],
            AppointmentStatus::CheckedIn => [AppointmentStatus::Completed, AppointmentStatus::Cancelled],
            AppointmentStatus::Expired => [AppointmentStatus::Confirmed, AppointmentStatus::CheckedIn, AppointmentStatus::Cancelled, AppointmentStatus::NoShow],
            AppointmentStatus::Completed, AppointmentStatus::Cancelled, AppointmentStatus::NoShow => [],
        };
    }

    /**
     * Correcciones manuales permitidas sobre una cita ya cerrada. Se registran en
     * audit_events mediante el trigger de la tabla (no se edita historial clínico).
     *
     * @return array<int, AppointmentStatus>
     */
    public function correctionsFrom(AppointmentStatus $status): array
    {
        return match ($status) {
            AppointmentStatus::Expired => [AppointmentStatus::Confirmed, AppointmentStatus::CheckedIn, AppointmentStatus::Cancelled, AppointmentStatus::NoShow],
            AppointmentStatus::NoShow => [AppointmentStatus::Confirmed, AppointmentStatus::CheckedIn, AppointmentStatus::Cancelled],
            AppointmentStatus::Cancelled => [AppointmentStatus::Pending, AppointmentStatus::Confirmed],
            AppointmentStatus::Completed => [],
            default => [],
        };
    }

    public function canTransition(Appointment $appointment, AppointmentStatus $target): bool
    {
        return in_array($target, $this->allowedTransitionsFrom($appointment->currentStatus()), true);
    }

    public function assertTransitionAllowed(Appointment $appointment, AppointmentStatus $target): void
    {
        if ($this->canTransition($appointment, $target)) {
            return;
        }

        throw new InvalidArgumentException(__('sigcm.schedule.errors.invalid_transition', [
            'from' => $appointment->currentStatus()->getLabel(),
            'to' => $target->getLabel(),
        ]));
    }

    /**
     * Estados ofrecidos al crear una cita: una cita no nace atendida ni cerrada.
     *
     * @return array<string, string>
     */
    public static function creatableOptions(): array
    {
        return collect(AppointmentStatus::schedulableCases())
            ->mapWithKeys(static fn (AppointmentStatus $status): array => [$status->value => $status->getLabel()])
            ->all();
    }

    /**
     * Estados a los que se puede corregir una cita ya cerrada.
     *
     * @return array<string, string>
     */
    public function correctionOptions(Appointment $appointment): array
    {
        return collect($this->correctionsFrom($appointment->currentStatus()))
            ->mapWithKeys(static fn (AppointmentStatus $status): array => [$status->value => $status->getLabel()])
            ->all();
    }
}
