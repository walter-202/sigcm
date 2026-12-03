<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AppointmentReschedule;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Historial de reprogramaciones de una cita.
 *
 * Es un registro de trazabilidad: se consulta junto con la cita y lo escribe
 * `sp_reprogramar_cita_segura`, nunca el usuario directamente. Recepción puede
 * verlo porque gestiona la agenda; nadie lo edita ni lo borra.
 * Permisos granulares opcionales para Shield: ViewAny:AppointmentReschedule,
 * View:AppointmentReschedule.
 */
class AppointmentReschedulePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:AppointmentReschedule')
            || $authUser->can('ViewAny:Appointment');
    }

    public function view(AuthUser $authUser, AppointmentReschedule $appointmentReschedule): bool
    {
        return $authUser->can('View:AppointmentReschedule')
            || $authUser->can('ViewAny:Appointment');
    }

    public function create(AuthUser $authUser): bool
    {
        return false;
    }

    public function update(AuthUser $authUser, AppointmentReschedule $appointmentReschedule): bool
    {
        return false;
    }

    public function delete(AuthUser $authUser, AppointmentReschedule $appointmentReschedule): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, AppointmentReschedule $appointmentReschedule): bool
    {
        return false;
    }

    public function forceDelete(AuthUser $authUser, AppointmentReschedule $appointmentReschedule): bool
    {
        return false;
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function replicate(AuthUser $authUser, AppointmentReschedule $appointmentReschedule): bool
    {
        return false;
    }

    public function reorder(AuthUser $authUser): bool
    {
        return false;
    }
}
