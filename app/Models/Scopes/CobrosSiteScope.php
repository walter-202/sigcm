<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use App\Models\Appointment;
use App\Models\Charge;
use App\Models\Doctor;
use App\Support\Sites\CurrentSite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Aísla cobros y pagos por sede, igual que {@see SiteScope} hace con la agenda.
 *
 * - `super_admin`: ve todas las sedes o solo la elegida.
 * - Cualquier otro rol: siempre acotado a sus sedes asignadas (y a la elegida
 *   cuando le pertenece).
 * - El médico, además, solo ve cobros/pagos de citas de sus propios pacientes:
 *   el permiso `View:Charge` no alcanza a la sede entera.
 *
 * Se registra en los modelos de la app, no en el paquete, porque depende de
 * `Site`, `Doctor` y `Appointment`.
 */
final class CobrosSiteScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::user();

        // Consola, migraciones y pruebas sin sesión: no se filtra.
        if ($user === null) {
            return;
        }

        $currentSite = app(CurrentSite::class);
        $column = $model->qualifyColumn((string) config('cobros.tenant.column', 'site_id'));

        if ($user->hasRole('super_admin')) {
            $siteId = $currentSite->id();

            if ($siteId !== null) {
                $builder->where($column, $siteId);
            }

            return;
        }

        $allowed = $user->sites()->pluck('sites.id')->all();
        $chosen = $currentSite->resolveId($user);

        if ($chosen !== null && in_array($chosen, $allowed, true)) {
            $builder->where($column, $chosen);
        } else {
            $builder->whereIn($column, $allowed === [] ? [-1] : $allowed);
        }

        $this->applyDoctorRestriction($builder, $model, $user->getAuthIdentifier());
    }

    /**
     * Un médico solo ve los cobros de las citas que atiende.
     */
    private function applyDoctorRestriction(Builder $builder, Model $model, int|string|null $userId): void
    {
        if ($userId === null) {
            return;
        }

        $isDoctor = Doctor::query()->where('user_id', $userId)->exists();

        if (! $isDoctor) {
            return;
        }

        $doctorAppointmentIds = Appointment::query()
            ->withoutGlobalScopes()
            ->select('appointments.id')
            ->whereIn('doctor_id', Doctor::query()->select('doctors.id')->where('user_id', $userId));

        if ($model->getTable() === 'cobros_charges') {
            $builder->whereIn($model->qualifyColumn('appointment_id'), $doctorAppointmentIds);

            return;
        }

        if ($model->getTable() === 'cobros_payments') {
            $chargeIds = Charge::query()
                ->withoutGlobalScopes()
                ->select('cobros_charges.id')
                ->whereIn('appointment_id', $doctorAppointmentIds);

            $builder->whereIn($model->qualifyColumn('charge_id'), $chargeIds);
        }
    }
}
