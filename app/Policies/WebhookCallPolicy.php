<?php

declare(strict_types=1);

namespace App\Policies;

use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;
use Walter\Cobros\Filament\Support\Permissions;
use Walter\Cobros\Filament\Support\SiteAccess;
use Walter\Cobros\Models\WebhookCall;

/**
 * Política de avisos recibidos del banco (`ReceivedNoticeResource`):
 * solo lectura filtrada por las sedes operadas por el usuario.
 */
class WebhookCallPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return Permissions::viewNotices($authUser);
    }

    public function view(AuthUser $authUser, WebhookCall $notice): bool
    {
        if (! Permissions::viewNotice($authUser)) {
            return false;
        }

        $siteIds = SiteAccess::siteIds($authUser);

        if ($siteIds === null) {
            return true;
        }

        $siteId = $notice->getAttribute((string) config('cobros.tenant.column', 'site_id'));

        return $siteId !== null && in_array((int) $siteId, $siteIds, true);
    }

    public function create(AuthUser $authUser): bool
    {
        return false;
    }

    public function update(AuthUser $authUser, WebhookCall $notice): bool
    {
        return false;
    }

    public function delete(AuthUser $authUser, WebhookCall $notice): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, WebhookCall $notice): bool
    {
        return false;
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function forceDelete(AuthUser $authUser, WebhookCall $notice): bool
    {
        return false;
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function replicate(AuthUser $authUser, WebhookCall $notice): bool
    {
        return false;
    }

    public function reorder(AuthUser $authUser): bool
    {
        return false;
    }
}
