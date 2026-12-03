<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Citas.
 *
 * Además del permiso de Shield, la cita debe pertenecer a una sede del usuario
 * (#36): abrir por URL una cita de otra sede devuelve 403. `super_admin` puede
 * ver cualquiera.
 *
 * **Decisión de producto (P1-D)**: un médico ve el resto de la agenda en modo
 * lectura, pero **solo opera sobre sus propias citas**. Atender, pasar a sala,
 * confirmar, reprogramar, marcar «no asistió», cancelar y abrir la consulta de
 * una cita ajena quedan prohibidos aunque tenga el permiso `Update:Appointment`.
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
            && $this->belongsToUserSite($authUser, $appointment)
            // Un médico no abre por URL la cita de otro médico (P1-D).
            && self::canActOnAppointment($authUser, $appointment);
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:Appointment');
    }

    /**
     * Operar sobre la cita (reprogramar, cancelar, atender…). El médico queda
     * acotado a su propia agenda; el resto de roles mantiene su alcance actual.
     */
    public function update(AuthUser $authUser, Appointment $appointment): bool
    {
        return $authUser->can('Update:Appointment')
            && $this->belongsToUserSite($authUser, $appointment)
            && $this->canActOnAppointment($authUser, $appointment);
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
     * Perfil médico de la cuenta, si existe. Es la misma fuente que usa la
     * consulta médica para saber a nombre de quién firma.
     */
    public static function doctorIdFor(AuthUser $authUser): ?int
    {
        if (! $authUser instanceof User) {
            return null;
        }

        $doctor = $authUser->doctor;

        return $doctor instanceof Doctor ? (int) $doctor->getKey() : null;
    }

    /**
     * Indica si la cuenta tiene perfil médico, es decir, si debe quedar acotada
     * a su propia agenda.
     */
    public static function isDoctor(AuthUser $authUser): bool
    {
        return self::doctorIdFor($authUser) !== null;
    }

    /**
     * Un médico solo opera sobre sus citas; el resto de roles, sobre las de su
     * sede. `admin_sede` y recepción conservan el alcance actual.
     */
    public static function canActOnAppointment(AuthUser $authUser, Appointment $appointment): bool
    {
        $ownDoctorId = self::doctorIdFor($authUser);

        if ($ownDoctorId === null) {
            return true;
        }

        return $ownDoctorId === (int) $appointment->getAttribute('doctor_id');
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
