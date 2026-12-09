<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Support;

use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Support\Facades\Auth;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;

/**
 * Acceso autorizado a pagos y cobros para las pantallas de cobros.
 *
 * El paquete no conoce la noción de sede de la app: aquí se resuelve con el
 * **modelo de pago de la app** (`CobrosServiceProvider::paymentModel()`, que en
 * sigcm es `App\Models\Payment` con `CobrosSiteScope`) y con las mismas reglas
 * que `ChargePolicy`.
 *
 * Regla: un pago que el usuario no puede ver se trata como «no existe»; no se
 * devuelve, no se muestra y nunca dispara una llamada al banco.
 */
final class SiteAccess
{
    /**
     * ¿El usuario opera la sede indicada? (`super_admin` opera todas).
     */
    public static function userCanOperateSite(?AuthUser $user, ?int $siteId): bool
    {
        if ($user === null) {
            return false;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('super_admin')) {
            return true;
        }

        if ($siteId === null || $siteId <= 0) {
            return false;
        }

        return method_exists($user, 'sites') && $user->sites()->whereKey($siteId)->exists();
    }

    /**
     * Sedes del usuario; `super_admin` recibe `null` (todas).
     *
     * @return list<int>|null
     */
    public static function siteIds(?AuthUser $user): ?array
    {
        if ($user === null) {
            return [];
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('super_admin')) {
            return null;
        }

        if (! method_exists($user, 'sites')) {
            return [];
        }

        /** @var list<int> $ids */
        $ids = $user->sites()->pluck('sites.id')->map(static fn ($id): int => (int) $id)->all();

        return $ids;
    }

    /**
     * Pago visible para el usuario actual, resuelto con el modelo de la app.
     *
     * El scope de sede del modelo filtra por sí solo; además se comprueba la
     * sede del cobro para cubrir el modo «Todas» de `super_admin` con una sede
     * elegida y cualquier ruta que esquive el scope.
     */
    public static function findPayment(int $paymentId, ?AuthUser $user = null): ?Payment
    {
        $user ??= Auth::user();

        if ($user === null) {
            return null;
        }

        /** @var class-string<Payment> $paymentModel */
        $paymentModel = CobrosServiceProvider::paymentModel();

        $payment = $paymentModel::query()->whereKey($paymentId)->first();

        if (! $payment instanceof Payment) {
            return null;
        }

        $siteId = (int) $payment->getAttribute((string) config('cobros.tenant.column', 'site_id'));

        return self::userCanOperateSite($user, $siteId) ? $payment : null;
    }

    /**
     * Cobro del pago, visible para el usuario actual.
     */
    public static function findChargeOf(Payment $payment, ?AuthUser $user = null): ?Charge
    {
        $user ??= Auth::user();

        if ($user === null) {
            return null;
        }

        $chargeId = $payment->getAttribute('charge_id');

        if ($chargeId === null) {
            return null;
        }

        /** @var class-string<Charge> $chargeModel */
        $chargeModel = CobrosServiceProvider::chargeModel();

        $charge = $chargeModel::query()->whereKey((int) $chargeId)->first();

        if (! $charge instanceof Charge) {
            return null;
        }

        $tenantColumn = (string) config('cobros.tenant.column', 'site_id');

        return self::userCanOperateSite($user, (int) $charge->getAttribute($tenantColumn))
            ? $charge
            : null;
    }

    /**
     * ¿El usuario puede operar (no solo ver) el cobro indicado?
     */
    public static function userCanCharge(?AuthUser $user, ?int $siteId): bool
    {
        return Permissions::chargeWithQr($user) && self::userCanOperateSite($user, $siteId);
    }

    /**
     * ¿El pago es un QR que todavía puede cambiar de estado?
     */
    public static function isOpenQr(Payment $payment): bool
    {
        return $payment->method === PaymentMethod::Qr
            && in_array($payment->status, [
                PaymentStatus::Processing,
                PaymentStatus::RequiresReview,
            ], true);
    }

    /**
     * Modelo de pago de la app (por si otra clase necesita la clase, no el query).
     *
     * @return class-string<Payment>
     */
    public static function paymentModel(): string
    {
        return CobrosServiceProvider::paymentModel();
    }

    /**
     * Carga la relación `charge` sin los scopes globales que trae el paquete.
     */
    public static function unscopedCharge(Payment $payment): ?Charge
    {
        $charge = $payment->charge;

        return $charge instanceof Charge ? $charge : null;
    }
}
