<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Payment;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Pagos (#39).
 *
 * Registrar y **verificar** son permisos distintos: quien cobra en ventanilla no
 * debe aprobar su propio comprobante (segregación de funciones).
 */
class PaymentPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:Payment');
    }

    /**
     * El pago debe pertenecer a una sede del usuario; es también la puerta del
     * comprobante (`/cobros/pagos/{payment}/comprobante`).
     */
    public function view(AuthUser $authUser, Payment $payment): bool
    {
        return $authUser->can('View:Payment')
            && ChargePolicy::belongsToUserSite($authUser, (int) $payment->getAttribute('site_id'));
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:Payment');
    }

    public function update(AuthUser $authUser, Payment $payment): bool
    {
        return $authUser->can('Update:Payment')
            && ChargePolicy::belongsToUserSite($authUser, (int) $payment->getAttribute('site_id'));
    }

    /**
     * Verificar o rechazar un pago informado.
     */
    public function verify(AuthUser $authUser, Payment $payment): bool
    {
        return $authUser->can('Verify:Payment')
            && ChargePolicy::belongsToUserSite($authUser, (int) $payment->getAttribute('site_id'));
    }

    public function delete(AuthUser $authUser, Payment $payment): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }
}
