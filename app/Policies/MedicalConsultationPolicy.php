<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\ConsultationStatus;
use App\Models\MedicalConsultation;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Consultas médicas.
 *
 * **Decisión de producto (P1-M)**: la historia clínica es **compartida en toda
 * la clínica**. Un médico puede consultar la historia y las consultas de un
 * paciente atendido en cualquier sede; no hay restricción de sede para la
 * lectura clínica. La escritura (registrar, editar, firmar) sigue acotada al
 * médico de la consulta o a quien tenga la firma delegada.
 *
 * Las lecturas entre sedes dejan rastro en `audit_events` con operación `READ`
 * (ver `ClinicalCrossSiteAccess`), para poder auditar quién miró qué.
 */
class MedicalConsultationPolicy
{
    use HandlesAuthorization;

    /**
     * Permiso Shield que habilita a un super_admin a registrar o firmar una
     * consulta a nombre de otro médico (por ejemplo, carga histórica).
     *
     * Se evalúa con `checkPermissionTo()` a propósito: el `Gate::before` de
     * Shield devuelve `true` para todo super_admin y ocultaría la falta del
     * permiso específico en una consulta normal al Gate.
     */
    public const SIGN_ON_BEHALF_PERMISSION = 'SignOnBehalf:MedicalConsultation';

    public const REGISTER_ON_BEHALF_PERMISSION = 'RegisterOnBehalf:MedicalConsultation';

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:MedicalConsultation');
    }

    public function view(AuthUser $authUser, MedicalConsultation $medicalConsultation): bool
    {
        return $authUser->can('View:MedicalConsultation');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:MedicalConsultation');
    }

    public function update(AuthUser $authUser, MedicalConsultation $medicalConsultation): bool
    {
        return $medicalConsultation->status !== ConsultationStatus::Signed
            && $authUser->can('Update:MedicalConsultation')
            && $this->canActForDoctor($authUser, $medicalConsultation);
    }

    public function delete(AuthUser $authUser, MedicalConsultation $medicalConsultation): bool
    {
        return $medicalConsultation->status !== ConsultationStatus::Signed
            && $authUser->can('Delete:MedicalConsultation')
            && $this->canActForDoctor($authUser, $medicalConsultation);
    }

    /**
     * Firmar es el acto clínico que vuelve inmutable la consulta: solo el médico
     * de la consulta puede firmarla, o un super_admin con el permiso específico.
     */
    public function sign(AuthUser $authUser, MedicalConsultation $medicalConsultation): bool
    {
        return self::allowsSign($authUser, $medicalConsultation);
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:MedicalConsultation');
    }

    public function restore(AuthUser $authUser, MedicalConsultation $medicalConsultation): bool
    {
        return $authUser->can('Restore:MedicalConsultation');
    }

    public function forceDelete(AuthUser $authUser, MedicalConsultation $medicalConsultation): bool
    {
        return $authUser->can('ForceDelete:MedicalConsultation');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:MedicalConsultation');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:MedicalConsultation');
    }

    public function replicate(AuthUser $authUser, MedicalConsultation $medicalConsultation): bool
    {
        return $authUser->can('Replicate:MedicalConsultation');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:MedicalConsultation');
    }

    /**
     * Evalúa la firma sin pasar por `Gate`, porque el `Gate::before` de Shield
     * concedería todo a super_admin y la regla exige un permiso explícito.
     */
    public static function allowsSign(AuthUser $authUser, MedicalConsultation $medicalConsultation): bool
    {
        if ($medicalConsultation->status === ConsultationStatus::Signed) {
            return false;
        }

        if (blank($medicalConsultation->doctor_id)) {
            return false;
        }

        if (! $authUser->can('Update:MedicalConsultation') && ! $authUser->can('Create:MedicalConsultation')) {
            return false;
        }

        return self::isOwnDoctor($authUser, (int) $medicalConsultation->doctor_id)
            || self::hasSignOnBehalfPermission($authUser);
    }

    /**
     * Indica si el usuario puede registrar y firmar consultas: tener perfil
     * médico propio o el permiso explícito de firma a nombre de otro médico.
     */
    public static function allowsRegisterAndSign(AuthUser $authUser): bool
    {
        if (! $authUser->can('Create:MedicalConsultation')) {
            return false;
        }

        return self::doctorIdFor($authUser) !== null
            || self::hasSignOnBehalfPermission($authUser);
    }

    /**
     * Perfil médico de la cuenta conectada, si existe.
     */
    public static function doctorIdFor(AuthUser $authUser): ?int
    {
        if (! $authUser instanceof User) {
            return null;
        }

        $doctorId = $authUser->doctor?->getKey();

        return $doctorId !== null ? (int) $doctorId : null;
    }

    /**
     * Permiso explícito de firma delegada. Solo aplica a super_admin, para que
     * ningún rol clínico lo obtenga por accidente.
     */
    public static function hasSignOnBehalfPermission(AuthUser $authUser): bool
    {
        if (! $authUser instanceof User) {
            return false;
        }

        return $authUser->hasRole('super_admin')
            && (
                $authUser->checkPermissionTo(self::SIGN_ON_BEHALF_PERMISSION)
                || $authUser->checkPermissionTo(self::REGISTER_ON_BEHALF_PERMISSION)
            );
    }

    private function canActForDoctor(AuthUser $authUser, MedicalConsultation $medicalConsultation): bool
    {
        if (blank($medicalConsultation->doctor_id)) {
            return false;
        }

        if (self::isOwnDoctor($authUser, (int) $medicalConsultation->doctor_id)) {
            return true;
        }

        return $authUser instanceof User && $authUser->hasRole('super_admin');
    }

    private static function isOwnDoctor(AuthUser $authUser, int $doctorId): bool
    {
        $ownDoctorId = self::doctorIdFor($authUser);

        return $ownDoctorId !== null && $ownDoctorId === $doctorId;
    }
}
