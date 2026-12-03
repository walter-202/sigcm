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
        return $authUser->can('View:ServicePrice');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:ServicePrice');
    }

    public function update(AuthUser $authUser, ServicePrice $price): bool
    {
        return $authUser->can('Update:ServicePrice') && ! $this->hasCharges($price);
    }

    public function delete(AuthUser $authUser, ServicePrice $price): bool
    {
        return $authUser->can('Delete:ServicePrice') && ! $this->hasCharges($price);
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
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
