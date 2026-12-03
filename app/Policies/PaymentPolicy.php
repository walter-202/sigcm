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
 * debe aprobar su propio comprobante.
 *
 * **Decisión vigente (ronda 5)**: la segregación de funciones se hace por
 * **permiso**, no comparando `registered_by` con quien verifica. Recepción no
 * tiene `Verify:Payment`, así que no puede aprobar ningún pago —tampoco el
 * suyo—; `super_admin` sí puede, y `verified_by` guarda quién aprobó. Prohibir
 * además que un `super_admin` verifique su propio pago es una decisión de
 * producto pendiente de Walter: en una clínica con un solo administrador
 * dejaría pagos sin verificar.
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
     *
     * La segregación de funciones viene del permiso `Verify:Payment`, no de
     * comparar `registered_by`: recepción no lo tiene y no puede aprobar nada.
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
