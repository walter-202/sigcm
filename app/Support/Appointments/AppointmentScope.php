<?php

declare(strict_types=1);

namespace App\Support\Appointments;

use App\Models\Appointment;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Alcance de la agenda por rol (decisión P1-D).
 *
 * Walter: «un médico solo ve sus propias citas». No es solo que no pueda
 * operarlas: no debe verlas ni en el listado, ni en el calendario, ni en el
 * dashboard, ni en la búsqueda global, ni abriéndolas por URL.
 *
 * El resto de roles (recepción, administrador de sede, superadministrador)
 * conserva el alcance por sede que ya aplica `SiteScope`.
 */
final class AppointmentScope
{
    /**
     * Limita la consulta a las citas del médico conectado, si tiene perfil.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function apply(Builder $query, ?User $user = null): Builder
    {
        $user ??= auth()->user();

        $doctorId = AppointmentPolicy::doctorIdFor($user ?? new User);

        if ($doctorId === null) {
            return $query;
        }

        return $query->where($query->qualifyColumn('doctor_id'), $doctorId);
    }

    /**
     * ¿El usuario conectado está acotado a su propia agenda?
     */
    public static function limitedToOwnDoctor(?User $user = null): bool
    {
        $user ??= auth()->user();

        return AppointmentPolicy::doctorIdFor($user ?? new User) !== null;
    }

    /**
     * Ids de las citas que el usuario puede ver. Útil para acotar consultas que
     * cuelgan de una cita (cobros, consultas médicas).
     *
     * @return list<int>
     */
    public static function visibleAppointmentIds(?User $user = null): array
    {
        $user ??= auth()->user();

        /** @var list<int> $ids */
        $ids = self::apply(Appointment::query(), $user)
            ->select('appointments.id')
            ->pluck('appointments.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return $ids;
    }
}
