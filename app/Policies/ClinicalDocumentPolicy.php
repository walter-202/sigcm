<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ClinicalDocument;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Documentos clínicos del paciente.
 *
 * Recepción no sube ni consulta documentos clínicos; solo los roles clínicos
 * (permiso `ViewAny:ClinicalRecord`) acceden a ellos. Permisos para Shield:
 * ViewAny:ClinicalDocument, View:ClinicalDocument, Create:ClinicalDocument.
 */
class ClinicalDocumentPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:ClinicalDocument')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function view(AuthUser $authUser, ClinicalDocument $clinicalDocument): bool
    {
        return $authUser->can('View:ClinicalDocument')
            || $authUser->can('ViewAny:ClinicalRecord');
    }

    public function create(AuthUser $authUser): bool
    {
        return $this->canWriteClinicalData($authUser);
    }

    public function update(AuthUser $authUser, ClinicalDocument $clinicalDocument): bool
    {
        return $this->canWriteClinicalData($authUser);
    }

    /**
     * La historia clínica no se borra: el documento se conserva para trazabilidad.
     */
    public function delete(AuthUser $authUser, ClinicalDocument $clinicalDocument): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, ClinicalDocument $clinicalDocument): bool
    {
        return $authUser->can('Restore:ClinicalDocument');
    }

    public function forceDelete(AuthUser $authUser, ClinicalDocument $clinicalDocument): bool
    {
        return false;
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:ClinicalDocument');
    }

    public function replicate(AuthUser $authUser, ClinicalDocument $clinicalDocument): bool
    {
        return $authUser->can('Replicate:ClinicalDocument');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:ClinicalDocument');
    }

    private function canWriteClinicalData(AuthUser $authUser): bool
    {
        return $authUser->can('Update:ClinicalRecord');
    }
}
