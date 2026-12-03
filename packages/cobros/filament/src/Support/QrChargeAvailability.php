<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Support;

use Walter\Cobros\Facades\Cobros;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Credential;

/**
 * Decide si un cobro puede cobrarse con QR en este momento.
 *
 * Condiciones (todas obligatorias):
 * 1. El cobro está abierto y tiene saldo.
 * 2. Su sede tiene una credencial **activa** para el driver QR.
 * 3. El driver del pago está registrado y soporta crear QR.
 *
 * La consulta de credenciales no usa el scope de tenant global: se filtra por
 * la sede del propio cobro, que es la única que puede cobrarlo.
 */
final class QrChargeAvailability
{
    private function __construct(
        public readonly bool $available,
        public readonly ?string $driverName,
        public readonly ?string $reason,
    ) {}

    /**
     * ¿Hay credenciales activas y el cobro es pagable?
     */
    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function reason(): ?string
    {
        return $this->reason;
    }

    public static function for(Charge $charge): self
    {
        if (! $charge->isOpen() || $charge->balance()->cents <= 0) {
            return new self(false, null, __('cobros-filament::qr.reasons.not_payable'));
        }

        $siteId = (int) $charge->getAttribute((string) config('cobros.tenant.column', 'site_id'));

        if ($siteId <= 0) {
            return new self(false, null, __('cobros-filament::qr.reasons.no_site'));
        }

        $credential = self::activeQrCredential($siteId);

        if (! $credential instanceof Credential) {
            return new self(false, null, __('cobros-filament::qr.reasons.no_credentials'));
        }

        $driver = (string) $credential->getAttribute('driver');

        if (! self::driverSupportsQr($driver)) {
            return new self(false, $driver, __('cobros-filament::qr.reasons.unsupported_driver'));
        }

        return new self(true, $driver, null);
    }

    public function driver(): ?string
    {
        return $this->driverName;
    }

    /**
     * ¿El driver `fake` está permitido en este entorno?
     *
     * El banco falso cobra de inmediato y sin dinero real: en producción no debe
     * ofrecerse ni aceptarse aunque exista una credencial `fake` guardada. Se
     * puede habilitar explícitamente con `COBROS_FAKE_ENABLED=true`.
     */
    public static function fakeDriverAllowed(): bool
    {
        if ((bool) config('cobros-filament.allow_fake', false)) {
            return true;
        }

        return app()->environment(['local', 'testing']);
    }

    private static function activeQrCredential(int $siteId): ?Credential
    {
        $configured = config('cobros-filament.qr_driver');

        $credentials = Credential::query()
            ->withoutGlobalScope('cobros_tenant')
            ->where((string) config('cobros.tenant.column', 'site_id'), $siteId)
            ->where('is_active', true)
            ->when(filled($configured), fn ($query) => $query->where('driver', $configured))
            ->when(! self::fakeDriverAllowed(), fn ($query) => $query->where('driver', '!=', 'fake'))
            ->orderByRaw("case when driver = 'baneco' then 0 else 1 end")
            ->get();

        foreach ($credentials as $credential) {
            if ($credential instanceof Credential) {
                return $credential;
            }
        }

        return null;
    }

    private static function driverSupportsQr(string $driver): bool
    {
        if ($driver === 'fake' && ! self::fakeDriverAllowed()) {
            return false;
        }

        try {
            $gateway = Cobros::driver($driver);
        } catch (\Throwable) {
            return false;
        }

        return method_exists($gateway, 'createQr');
    }
}
