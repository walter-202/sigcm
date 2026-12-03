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
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Facades\Cobros;
use Walter\Cobros\Filament\Actions\CobrarConQrAction;
use Walter\Cobros\Filament\Livewire\QrChargePanel;
use Walter\Cobros\Filament\Support\QrChargeAvailability;
use Walter\Cobros\Models\Credential;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Support\ChargeFlow;

/**
 * Acción «Cobrar con QR» (SIG-COB-50).
 *
 * Criterios: se muestra el QR y el monto; el sondeo cierra el modal con un toast
 * cuando el pago local pasa a completado; regenerar con anulación no confirmada
 * muestra un mensaje claro y **no** crea un segundo QR; la acción solo aparece
 * con credenciales activas de la sede y cobro pagable.
 */
class CobrarConQrTest extends TestCase
{
    private User $recepcion;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $this->site = Site::query()->orderBy('id')->firstOrFail();
        session([CurrentSite::SESSION_KEY => (int) $this->site->getKey()]);

        DB::connection('pgsql')->beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::connection('pgsql')->rollBack();
        DB::purge('pgsql');

        parent::tearDown();
    }

    private function credencial(string $driver = 'fake'): Credential
    {
        $credential = new Credential([
            'driver' => $driver,
            'environment' => 'production',
            'payload' => ['username' => 'demo', 'password' => 'clave', 'base_url' => 'https://sandbox.example.test'],
            'public_config' => ['base_url' => 'https://sandbox.example.test'],
            'is_active' => true,
        ]);
        $credential->setAttribute('site_id', (int) $this->site->getKey());
        $credential->save();

        return $credential;
    }

    private function cobroAbierto(int $cents = 15000): Charge
    {
        return Charge::query()->create([
            'site_id' => $this->site->getKey(),
            'concept' => 'Consulta de prueba QR',
            'amount_cents' => $cents,
            'currency' => 'BOB',
            'status' => 'open',
        ]);
    }

    public function test_la_accion_se_oculta_sin_credenciales_activas(): void
    {
        $this->actingAs($this->recepcion);
        $charge = $this->cobroAbierto();

        $this->assertFalse(CobrarConQrAction::isVisibleFor($charge));
        $this->assertFalse(QrChargeAvailability::for($charge)->isAvailable());

        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->assertActionHidden('cobrarConQr');
    }

    public function test_la_accion_se_oculta_si_el_cobro_no_es_pagable(): void
    {
        $this->credencial();
        $this->actingAs($this->recepcion);

        $charge = $this->cobroAbierto();
        $charge->forceFill(['status' => 'paid', 'paid_amount_cents' => 15000])->save();

        $this->assertFalse(CobrarConQrAction::isVisibleFor($charge->refresh()));
    }

    public function test_la_accion_se_muestra_con_credenciales_y_cobro_pagable(): void
    {
        $this->credencial();
        $this->actingAs($this->recepcion);

        $charge = $this->cobroAbierto();

        $this->assertTrue(CobrarConQrAction::isVisibleFor($charge));

        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->assertActionVisible('cobrarConQr');
    }

    public function test_el_modal_muestra_el_qr_y_el_monto(): void
    {
        $this->credencial();
        $this->actingAs($this->recepcion);

        $charge = $this->cobroAbierto();

        $component = Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->mountAction('cobrarConQr');

        $payment = Payment::query()
            ->where('charge_id', $charge->getKey())
            ->where('method', PaymentMethod::Qr->value)
            ->firstOrFail();

        $this->assertNotNull($payment->getAttribute('external_id'));

        $html = $component->html();

        $this->assertStringContainsString($charge->amount->format(), $html);
    }

    public function test_el_sondeo_lleva_el_pago_a_completado_y_cierra_con_un_toast(): void
    {
        $this->credencial();
        $this->actingAs($this->recepcion);

        $charge = $this->cobroAbierto();
        $payment = app(ChargeFlow::class)->startQr($charge, 'fake');

        $this->assertTrue($payment->isProcessing());

        // El banco confirma: el worker deja el pago completado en la base.
        $payment->forceFill([
            'status' => PaymentStatus::Completed,
            'completed_at' => now(),
        ])->save();

        Livewire::test(QrChargePanel::class, ['paymentId' => (int) $payment->getKey()])
            ->call('refreshPaymentStatus')
            ->assertSet('completed', true)
            ->assertDispatched('cobros-qr-completed');

        // El evento cierra el modal de la acción en la ficha del cobro.
        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->mountAction('cobrarConQr')
            ->call('cerrarCobroQr', $payment->getKey())
            ->assertSet('mountedActions', []);
    }

    public function test_regenerar_con_anulacion_no_confirmada_no_crea_un_segundo_qr(): void
    {
        $this->credencial();
        $this->actingAs($this->recepcion);

        $charge = $this->cobroAbierto();

        // El driver fake rechaza la anulación en este escenario.
        $gateway = Cobros::driver('fake');
        if (method_exists($gateway, 'rejectingCancel')) {
            $gateway->rejectingCancel();
        }

        $payment = app(ChargeFlow::class)->startQr($charge, 'fake');

        Livewire::test(QrChargePanel::class, ['paymentId' => (int) $payment->getKey()])
            ->call('regenerate');

        // Solo queda el pago original: no nace un segundo QR.
        $this->assertSame(
            1,
            Payment::query()->where('charge_id', $charge->getKey())->count(),
        );

        $this->assertSame(
            $payment->getKey(),
            Payment::query()->where('charge_id', $charge->getKey())->value('id'),
        );
    }

    public function test_un_usuario_sin_permiso_de_cobro_no_ve_la_accion(): void
    {
        $this->credencial();

        // Rol de solo lectura de cobros: puede ver el cobro, no cobrar.
        Role::findOrCreate('consulta_cobros', 'web');
        $user = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
        $user->syncRoles(['consulta_cobros']);
        $user->givePermissionTo(['ViewAny:Charge', 'View:Charge']);

        $charge = $this->cobroAbierto();

        $this->actingAs($user);

        $this->assertFalse(CobrarConQrAction::isVisibleFor($charge));
    }
}
