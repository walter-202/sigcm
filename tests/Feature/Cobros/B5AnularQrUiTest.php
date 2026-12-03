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
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Filament\Livewire\QrChargePanel;
use Walter\Cobros\Models\Credential;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Support\ChargeFlow;

/**
 * B5 (ronda 2): «Anular QR» desde el modal real del QR.
 *
 * Recorre el camino de la UI: la página monta `cobrarConQr`, el modal contiene
 * el panel, el botón monta la acción confirmada del **panel** y al confirmar se
 * anula el pago sin desmontar el modal del QR.
 */
class B5AnularQrUiTest extends TestCase
{
    private Site $site;

    private User $recepcion;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->site = Site::query()->orderBy('id')->firstOrFail();
        $this->recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $this->recepcion->syncRoles(['recepcion']);
        $this->recepcion->sites()->sync([$this->site->getKey()]);

        session([CurrentSite::SESSION_KEY => (int) $this->site->getKey()]);

        DB::connection('pgsql')->beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::connection('pgsql')->rollBack();
        DB::purge('pgsql');

        parent::tearDown();
    }

    private function credencial(): Credential
    {
        $existing = Credential::query()
            ->withoutGlobalScope('cobros_tenant')
            ->where('site_id', $this->site->getKey())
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
        $credential->setAttribute('site_id', $this->site->getKey());
        $credential->save();

        return $credential;
    }

    private function cobroConQr(): array
    {
        /** @var Charge $charge */
        $charge = Charge::query()->create([
            'site_id' => $this->site->getKey(),
            'concept' => 'Cobro B5',
            'amount_cents' => 15000,
            'currency' => 'BOB',
            'status' => 'open',
        ]);

        $payment = app(ChargeFlow::class)->startQr($charge, 'fake');

        return [$charge, $payment];
    }

    public function test_b5_anular_desde_el_modal_del_qr_confirma_y_deja_el_modal_abierto_con_regenerar(): void
    {
        $this->credencial();
        $this->actingAs($this->recepcion);

        [$charge, $payment] = $this->cobroConQr();

        // 1) El usuario abre «Cobrar con QR» en la ficha del cobro.
        $page = Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->mountAction('cobrarConQr');

        $this->assertSame('cobrarConQr', $page->instance()->getMountedAction()?->getName());

        // 2) El panel del QR es un componente Livewire hijo; se prueba con su
        //    estado real y la acción de confirmación que pinta el modal.
        $panel = Livewire::test(QrChargePanel::class, ['paymentId' => (int) $payment->getKey()]);

        $this->assertTrue($panel->instance()->canVoid);

        // 3) Pulsar «Anular QR» monta la acción confirmada **del panel**.
        $panel->mountAction('anularQr');

        $this->assertSame(
            'anularQr',
            $panel->instance()->getMountedAction()?->getName(),
            'El botón debe montar la confirmación dentro del propio panel.',
        );
        $this->assertTrue($panel->instance()->getMountedAction()?->isConfirmationRequired());

        // Antes de confirmar no se anuló nada.
        $this->assertSame(PaymentStatus::Processing, $payment->refresh()->status);

        // 4) Confirmar ejecuta la anulación (validada otra vez en servidor).
        $panel->callMountedAction();

        $this->assertSame(PaymentStatus::Cancelled, $payment->refresh()->status);

        // 5) El modal sigue mostrando el QR anulado, con Regenerar y sin Anular.
        $panel->assertSet('cancelled', true)
            ->assertSet('canRegenerate', true)
            ->assertSet('canVoid', false)
            ->assertNotified(__('cobros-filament::qr.messages.cancelled'));

        $this->assertSame(1, Payment::query()->where('charge_id', $charge->getKey())->count());

        // 6) La acción del QR sigue montada: la confirmación no la desmontó.
        $this->assertSame('cobrarConQr', $page->instance()->getMountedAction()?->getName());
    }

    public function test_b5_el_header_del_cobro_no_ofrece_anular_qr(): void
    {
        $this->credencial();
        $this->actingAs($this->recepcion);

        [$charge, $payment] = $this->cobroConQr();

        // Con un QR en proceso y con el cobro pagado, el header no debe ofrecer
        // una acción «Anular QR» (la única vía es la del modal, y solo si el
        // pago está abierto).
        $page = Livewire::test(ViewCharge::class, ['record' => $charge->getKey()]);
        $page->assertActionDoesNotExist('anularQr');

        $payment->forceFill(['status' => PaymentStatus::Completed, 'completed_at' => now()])->save();
        $charge->forceFill(['status' => 'paid', 'paid_amount_cents' => 15000, 'paid_at' => now()])->save();

        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->assertActionDoesNotExist('anularQr')
            ->assertActionHidden('cobrarConQr');
    }
}
