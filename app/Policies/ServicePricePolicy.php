<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ServicePrice;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;
use Walter\Cobros\Models\Charge;

/**
 * Precios de servicio (#37): administración crea y edita; un precio con cobros
 * asociados no se edita (se cierra la vigencia y se crea uno nuevo).
 *
 * Un administrador de sede solo toca los precios de su sede: los globales (sin
 * sede) y los de otras sedes quedan fuera de su alcance.
 */
class ServicePricePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:ServicePrice');
    }

    public function view(AuthUser $authUser, ServicePrice $price): bool
    {
        return $authUser->can('View:ServicePrice')
            && $this->belongsToUserSite($authUser, $price);
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:ServicePrice');
    }

    public function update(AuthUser $authUser, ServicePrice $price): bool
    {
        return $authUser->can('Update:ServicePrice')
            && $this->belongsToUserSite($authUser, $price)
            && ! $this->hasCharges($price);
    }

    public function delete(AuthUser $authUser, ServicePrice $price): bool
    {
        return $authUser->can('Delete:ServicePrice')
            && $this->belongsToUserSite($authUser, $price)
            && ! $this->hasCharges($price);
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    /**
     * Un precio con sede debe ser de una sede del usuario; un precio global
     * (sin sede, aplica a todas) solo lo administra quien ve todas las sedes.
     */
    private function belongsToUserSite(AuthUser $authUser, ServicePrice $price): bool
    {
        if (method_exists($authUser, 'hasRole') && $authUser->hasRole('super_admin')) {
            return true;
        }

        $siteId = $price->getAttribute('site_id');

        if ($siteId === null) {
            return false;
        }

        return method_exists($authUser, 'sites')
            && $authUser->sites()->whereKey((int) $siteId)->exists();
    }

    /**
     * ¿El precio ya tiene cobros? Entonces es histórico y no se toca.
     */
    private function hasCharges(ServicePrice $price): bool
    {
        return Charge::query()
            ->where('service_price_id', $price->getKey())
            ->exists();
    }
}
