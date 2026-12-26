<?php

declare(strict_types=1);

namespace App\Support\Appointments;

use App\Models\Doctor;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

final class DoctorSiteAssignment
{
    /** @param Builder<Doctor> $doctors
     * @return Builder<Doctor>
     */
    public static function options(Builder $doctors, ?int $siteId): Builder
    {
        return $doctors->where('is_active', true)
            ->whereHas('sites', fn (Builder $sites) => $sites->whereKey($siteId));
    }

    /** Mantiene la asignación vigente hasta confirmar la escritura de la cita. */
    public static function ensure(int $doctorId, ?int $siteId): void
    {
        if ($siteId === null) {
            throw new InvalidArgumentException(__('sedes.errors.site_required'));
        }

        $assigned = Doctor::query()
            ->join('doctor_site', 'doctor_site.doctor_id', '=', 'doctors.id')
            ->where('doctor_site.site_id', $siteId)
            ->where('doctors.is_active', true)
            ->whereKey($doctorId)
            ->sharedLock()
            ->first(['doctors.id']);

        if ($assigned === null) {
            throw new InvalidArgumentException(__('sedes.errors.doctor_not_in_site'));
        }
    }
}
