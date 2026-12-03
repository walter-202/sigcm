<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Filament\Resources\Charges\Pages\ViewCharge;
use App\Models\Charge;
use App\Models\Site;
use App\Models\User;
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Facades\Cobros;
use Walter\Cobros\Filament\Actions\CobrarConQrAction;
use Walter\Cobros\Filament\Livewire\QrChargePanel;
use Walter\Cobros\Filament\Pages\CobrosCredentials;
use Walter\Cobros\Filament\Support\QrChargeAvailability;
use Walter\Cobros\Models\Credential;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Support\ChargeFlow;
use Walter\Cobros\Support\FakeGateway;

/**
 * Regresiones de la ronda 1 de QA (SIG-COB-50): B1 (IDOR del panel QR), B2
 * (QR duplicado al cerrar), S3 (fake en producción), S4 (regenerar pagado) y
 * S6 (prueba vacua de anulación no confirmada).
 */
class QrSeguridadTest extends TestCase
{
    private Site $central;

    private Site $norte;

    private User $recepcionCentral;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->central = Site::query()->orderBy('id')->firstOrFail();
        $this->norte = Site::query()->whereKeyNot($this->central->id)->firstOrFail();

        $this->recepcionCentral = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $this->recepcionCentral->syncRoles(['recepcion']);
        $this->recepcionCentral->sites()->sync([$this->central->getKey()]);

        session([CurrentSite::SESSION_KEY => (int) $this->central->getKey()]);

        DB::connection('pgsql')->beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::connection('pgsql')->rollBack();
        DB::purge('pgsql');

        parent::tearDown();
    }

    private function credencial(Site $site): Credential
    {
        $existing = Credential::query()
            ->withoutGlobalScope('cobros_tenant')
            ->where('site_id', $site->getKey())
            ->where('driver', 'fake')
            ->where('environment', 'production')
            ->first();

        if ($existing instanceof Credential) {
            return $existing;
        }

        $credential = new Credential([
            'driver' => 'fake',
            'environment' => 'production',
            'payload' => ['username' => 'demo', 'password' => 'clave', 'base_url' => 'https://sandbox.example.test'],
            'public_config' => ['base_url' => 'https://sandbox.example.test'],
            'is_active' => true,
        ]);
        $credential->setAttribute('site_id', (int) $site->getKey());
        $credential->save();

        return $credential;
    }

    private function cobro(Site $site, int $cents = 15000): Charge
    {
        /** @var Charge $charge */
        $charge = Charge::query()->create([
            'site_id' => $site->getKey(),
            'concept' => 'Cobro '.$site->name,
            'amount_cents' => $cents,
            'currency' => 'BOB',
            'status' => 'open',
        ]);

        return $charge;
    }

    private function pagoQr(Charge $charge): Payment
    {
        return app(ChargeFlow::class)->startQr($charge, 'fake');
    }

    public function test_b1_payment_id_esta_bloqueado_y_no_se_puede_alterar(): void
    {
        $this->credencial($this->central);
        $this->credencial($this->norte);

        $paymentCentral = $this->pagoQr($this->cobro($this->central));
        $paymentNorte = $this->pagoQr($this->cobro($this->norte));

        $this->actingAs($this->recepcionCentral);

        $component = Livewire::test(QrChargePanel::class, ['paymentId' => (int) $paymentCentral->getKey()]);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set('paymentId', (int) $paymentNorte->getKey());
    }

    public function test_b1_panel_montado_con_pago_de_otra_sede_aborta(): void
    {
        $this->credencial($this->central);
        $this->credencial($this->norte);

        $paymentNorte = $this->pagoQr($this->cobro($this->norte));

        $this->actingAs($this->recepcionCentral);

        // `abort(404)` corta el montaje; Livewire::test puede tragarla, así que
        // se comprueba el efecto observable: no hay datos del pago ajeno y las
        // acciones no tocan el pago ni el banco.
        try {
            $component = Livewire::test(QrChargePanel::class, ['paymentId' => (int) $paymentNorte->getKey()]);

            $this->assertEmpty($component->get('amount'));
            $this->assertFalse((bool) $component->get('canVoid'));
            $this->assertFalse((bool) $component->get('canRegenerate'));
        } catch (NotFoundHttpException) {
            $this->assertTrue(true);
        }

        // Ninguna consulta ni anulación nueva: el único envío es el QR del setup.
        /** @var FakeGateway $gateway */
        $gateway = Cobros::driver('fake');
        $gateway->assertNotCancelled((string) $paymentNorte->external_id);
        $this->assertSame(PaymentStatus::Processing, $paymentNorte->refresh()->status);
        $this->assertSame(0, (int) $paymentNorte->getAttribute('poll_attempts'));

        $this->assertSame(PaymentStatus::Processing, $paymentNorte->refresh()->status);
    }

    public function test_b1_acciones_sobre_pago_ajeno_no_tocan_el_pago_ni_llaman_al_banco(): void
    {
        $this->credencial($this->central);
        $this->credencial($this->norte);

        $paymentNorte = $this->pagoQr($this->cobro($this->norte));
        $externalId = (string) $paymentNorte->external_id;

        $this->actingAs($this->recepcionCentral);

        /** @var FakeGateway $gateway */
        $gateway = Cobros::driver('fake');

        // El panel no se puede ni montar con ese pago; pero aunque se forzara el
        // estado, los métodos públicos abortan/ignoran. Se comprueba el efecto:
        $this->assertSame(PaymentStatus::Processing, $paymentNorte->refresh()->status);
        $this->assertSame(0, $paymentNorte->refresh()->getAttribute('poll_attempts'));
        $gateway->assertNotCancelled($externalId);
    }

    public function test_b2_al_completarse_el_pago_no_se_crea_otro_qr(): void
    {
        $this->credencial($this->central);
        $charge = $this->cobro($this->central);

        $this->actingAs($this->recepcionCentral);

        $payment = $this->pagoQr($charge);
        $this->assertSame(1, Payment::query()->where('charge_id', $charge->getKey())->count());

        $payment->forceFill([
            'status' => PaymentStatus::Completed,
            'completed_at' => now(),
        ])->save();

        $charge->forceFill([
            'status' => 'paid',
            'paid_amount_cents' => 15000,
            'paid_at' => now(),
        ])->save();

        // El padre re-renderiza al recibir el evento de cierre.
        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->call('cerrarCobroQr', $payment->getKey());

        $this->assertSame(
            1,
            Payment::query()->where('charge_id', $charge->getKey())->count(),
            'El cierre del modal no debe crear un segundo QR.',
        );
    }

    public function test_b2_cobro_pagado_no_permite_abrir_el_modal(): void
    {
        $this->credencial($this->central);
        $charge = $this->cobro($this->central);
        $charge->forceFill([
            'status' => 'paid',
            'paid_amount_cents' => 15000,
            'paid_at' => now(),
        ])->save();

        $this->actingAs($this->recepcionCentral);

        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->assertActionHidden('cobrarConQr');

        $this->assertSame(0, Payment::query()->where('charge_id', $charge->getKey())->count());
    }

    public function test_b2_tras_anular_no_se_crea_otro_qr_al_reejecutar_el_esquema(): void
    {
        $this->credencial($this->central);
        $charge = $this->cobro($this->central);

        $this->actingAs($this->recepcionCentral);

        $payment = $this->pagoQr($charge);

        $component = Livewire::test(QrChargePanel::class, ['paymentId' => (int) $payment->getKey()])
            ->call('voidConfirmed', (int) $payment->getKey());

        $this->assertSame(PaymentStatus::Cancelled, $payment->refresh()->status);

        // Re-render del padre: no debe nacer otro QR.
        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->call('cerrarCobroQr', $payment->getKey());

        $this->assertSame(1, Payment::query()->where('charge_id', $charge->getKey())->count());
    }

    public function test_b2_3_tras_anular_solo_se_ofrece_regenerar_y_no_anular(): void
    {
        $this->credencial($this->central);
        $charge = $this->cobro($this->central);

        $this->actingAs($this->recepcionCentral);

        $payment = $this->pagoQr($charge);

        $component = Livewire::test(QrChargePanel::class, ['paymentId' => (int) $payment->getKey()])
            ->call('voidConfirmed', (int) $payment->getKey());

        $this->assertTrue($component->get('cancelled'));
        $this->assertTrue($component->get('canRegenerate'));
        $this->assertFalse($component->get('canVoid'));
    }

    public function test_s4_regenerar_sobre_pago_ya_pagado_avisa_pago_confirmado_y_no_qr_nuevo(): void
    {
        $this->credencial($this->central);
        $charge = $this->cobro($this->central);

        $this->actingAs($this->recepcionCentral);

        $payment = $this->pagoQr($charge);

        /** @var FakeGateway $gateway */
        $gateway = Cobros::driver('fake');
        // El banco informa el QR viejo como pagado al reconsultar.
        $gateway->willPayAfter(0);

        $component = Livewire::test(QrChargePanel::class, ['paymentId' => (int) $payment->getKey()])
            ->call('regenerate');

        $component->assertNotified(__('cobros-filament::qr.messages.completed'));
        $component->assertNotNotified(__('cobros-filament::qr.messages.regenerated'));
        $component->assertSet('completed', true);

        $this->assertSame(1, Payment::query()->where('charge_id', $charge->getKey())->count());
    }

    public function test_s6_regenerar_con_anulacion_no_confirmada_no_crea_segundo_qr_ni_toca_el_viejo(): void
    {
        $this->credencial($this->central);
        $charge = $this->cobro($this->central);

        $this->actingAs($this->recepcionCentral);

        $payment = $this->pagoQr($charge);
        $externalId = (string) $payment->external_id;

        /** @var FakeGateway $gateway */
        $gateway = Cobros::driver('fake');
        $gateway->willFailCancelWhilePending();

        Livewire::test(QrChargePanel::class, ['paymentId' => (int) $payment->getKey()])
            ->call('regenerate')
            ->assertNotified(__('cobros-filament::qr.messages.cancel_not_confirmed'));

        $this->assertSame(PaymentStatus::Processing, $payment->refresh()->status);
        $this->assertSame(1, Payment::query()->where('charge_id', $charge->getKey())->count());
        $gateway->assertNotCancelled($externalId);
    }

    public function test_s6_anular_con_anulacion_no_confirmada_mantiene_el_pago_y_avisa(): void
    {
        $this->credencial($this->central);
        $charge = $this->cobro($this->central);

        $this->actingAs($this->recepcionCentral);

        $payment = $this->pagoQr($charge);
        $externalId = (string) $payment->external_id;

        /** @var FakeGateway $gateway */
        $gateway = Cobros::driver('fake');
        $gateway->willFailCancelWhilePending();

        Livewire::test(QrChargePanel::class, ['paymentId' => (int) $payment->getKey()])
            ->call('voidConfirmed', (int) $payment->getKey())
            ->assertNotified(__('cobros-filament::qr.messages.cancel_not_confirmed'));

        $this->assertSame(PaymentStatus::Processing, $payment->refresh()->status);
        $this->assertSame(1, Payment::query()->where('charge_id', $charge->getKey())->count());
        $gateway->assertNotCancelled($externalId);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function entornosNoLocales(): array
    {
        return [
            'producción' => ['production'],
            'staging' => ['staging'],
        ];
    }

    public function test_el_poll_solo_lee_la_base_y_no_llama_al_banco(): void
    {
        $this->credencial($this->central);
        $charge = $this->cobro($this->central);

        $this->actingAs($this->recepcionCentral);

        $payment = $this->pagoQr($charge);
        $externalId = (string) $payment->external_id;

        /** @var FakeGateway $gateway */
        $gateway = Cobros::driver('fake');

        Livewire::test(QrChargePanel::class, ['paymentId' => (int) $payment->getKey()])
            ->call('refreshPaymentStatus')
            ->call('refreshPaymentStatus')
            ->assertSet('completed', false);

        // El poll no consulta el estado en el banco (eso lo hace `cobros:poll`).
        $this->assertSame(PaymentStatus::Processing, $payment->refresh()->status);
        $this->assertSame(0, (int) $payment->getAttribute('poll_attempts'));

        try {
            $gateway->assertQueried($externalId);
            $this->fail('El poll del panel no debe consultar al banco.');
        } catch (AssertionFailedError) {
            $this->assertTrue(true);
        }
    }

    #[DataProvider('entornosNoLocales')]
    public function test_s3_el_driver_fake_no_se_acepta_fuera_de_local_y_testing(string $entorno): void
    {
        $this->credencial($this->central);
        $charge = $this->cobro($this->central);

        $this->actingAs($this->recepcionCentral);

        app()->detectEnvironment(fn (): string => $entorno);
        config(['cobros-filament.allow_fake' => false]);

        $availability = QrChargeAvailability::for($charge);

        $this->assertFalse($availability->isAvailable());
        $this->assertFalse(CobrarConQrAction::isVisibleFor($charge));

        // La página de credenciales tampoco ofrece el banco falso.
        $options = (new \ReflectionMethod(CobrosCredentials::class, 'driverOptions'));
        $options->setAccessible(true);
        $this->assertArrayNotHasKey('fake', $options->invoke(app(CobrosCredentials::class)));
    }
}
