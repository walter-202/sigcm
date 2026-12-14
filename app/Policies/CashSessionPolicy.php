<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CashSession;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Caja diaria (#40).
 *
 * Cada cajero ve y cierra **su** caja en sus sedes; `ViewAny:CobrosReport`
 * (administración) permite ver todas.
 */
class CashSessionPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:CashSession');
    }

    public function view(AuthUser $authUser, CashSession $session): bool
    {
        if (! $authUser->can('View:CashSession')) {
            return false;
        }

        if ($this->isSuperAdmin($authUser)) {
            return true;
        }

        if (! $this->belongsToUserSite($authUser, (int) $session->site_id)) {
            return false;
        }

        return $authUser->can('ViewAny:CobrosReport')
            || (int) $session->user_id === (int) $authUser->getAuthIdentifier();
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:CashSession');
    }

    public function update(AuthUser $authUser, CashSession $session): bool
    {
        if (! $authUser->can('Update:CashSession') || $session->isClosed()) {
            return false;
        }

        if ($this->isSuperAdmin($authUser)) {
            return true;
        }

        if (! $this->belongsToUserSite($authUser, (int) $session->site_id)) {
            return false;
        }

        return $authUser->can('ViewAny:CobrosReport')
            || (int) $session->user_id === (int) $authUser->getAuthIdentifier();
    }

    public function delete(AuthUser $authUser, CashSession $session): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    /**
     * Exportar el reporte diario de cajas.
     */
    public function export(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:CobrosReport');
    }

    private function isSuperAdmin(AuthUser $authUser): bool
    {
        return method_exists($authUser, 'hasRole') && $authUser->hasRole('super_admin');
    }

    private function belongsToUserSite(AuthUser $authUser, int $siteId): bool
    {
        return method_exists($authUser, 'sites')
            && $authUser->sites()->whereKey($siteId)->exists();
    }
}
