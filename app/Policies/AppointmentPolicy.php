<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Appointment;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Citas.
 *
 * Además del permiso de Shield, la cita debe pertenecer a una sede del usuario
 * (#36): abrir por URL una cita de otra sede devuelve 403. `super_admin` puede
 * ver cualquiera.
 */
class AppointmentPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:Appointment');
    }

    public function view(AuthUser $authUser, Appointment $appointment): bool
    {
        return $authUser->can('View:Appointment')
            && $this->belongsToUserSite($authUser, $appointment);
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:Appointment');
    }

    public function update(AuthUser $authUser, Appointment $appointment): bool
    {
        return $authUser->can('Update:Appointment')
            && $this->belongsToUserSite($authUser, $appointment);
    }

    public function delete(AuthUser $authUser, Appointment $appointment): bool
    {
        return $authUser->can('Delete:Appointment')
            && $this->belongsToUserSite($authUser, $appointment);
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:Appointment');
    }

    public function restore(AuthUser $authUser, Appointment $appointment): bool
    {
        return $authUser->can('Restore:Appointment')
            && $this->belongsToUserSite($authUser, $appointment);
    }

    public function forceDelete(AuthUser $authUser, Appointment $appointment): bool
    {
        return $authUser->can('ForceDelete:Appointment')
            && $this->belongsToUserSite($authUser, $appointment);
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:Appointment');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:Appointment');
    }

    public function replicate(AuthUser $authUser, Appointment $appointment): bool
    {
        return $authUser->can('Replicate:Appointment')
            && $this->belongsToUserSite($authUser, $appointment);
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:Appointment');
    }

    /**
     * `super_admin` opera en todas las sedes; el resto, solo en las asignadas.
     */
    private function belongsToUserSite(AuthUser $authUser, Appointment $appointment): bool
    {
        if (method_exists($authUser, 'hasRole') && $authUser->hasRole('super_admin')) {
            return true;
        }

        return method_exists($authUser, 'sites')
            && $authUser->sites()->whereKey($appointment->siteIdentifier())->exists();
    }
}
