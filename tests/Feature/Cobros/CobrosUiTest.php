<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Actions\Cobros\AbrirCaja;
use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\CashSessions\Pages\ListCashSessions;
use App\Filament\Resources\CashSessions\Pages\ViewCashSession;
use App\Filament\Resources\Charges\Pages\ListCharges;
use App\Filament\Resources\Charges\Pages\ViewCharge;
use App\Models\Appointment;
use App\Models\CashSession;
use App\Models\Charge;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;
use Walter\Cobros\CobrosServiceProvider;

/**
 * Pagos, verificación y caja desde las páginas reales de Filament (#39, #40).
 */
class CobrosUiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');

        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'America/La_Paz'));
        Storage::fake('local');
        // El comprobante ya está en el disco privado; `FileUpload` entrega la
        // ruta relativa en el estado del formulario.
        Storage::disk('local')->put('comprobantes/comprobante.jpg', 'fake-image');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  callable(): void  $test
     */
    private function enTransaccion(callable $test): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $test();
        } finally {
            $connection->rollBack();
        }
    }

    private function usuario(string $email, string $role): User
    {
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->syncRoles([$role]);

        return $user;
    }

    private function cobro(string $price = '100.00'): Charge
    {
        $patient = Patient::query()->orderBy('id')->firstOrFail();
        $doctor = Doctor::query()->orderBy('id')->firstOrFail();
        $site = Site::query()->orderBy('id')->firstOrFail();
        $service = Service::factory()->create();

        ServicePrice::factory()->for($service)->price($price)->create(['site_id' => $site->id]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'site_id' => $site->id,
            'service_id' => $service->id,
            'status' => AppointmentStatus::Pending,
        ]);

        return app(SincronizarCobroDeCita::class)->execute($appointment);
    }

    private function abrirCaja(User $user, Site $site): CashSession
    {
        return app(AbrirCaja::class)->execute((int) $user->id, (int) $site->id);
    }

    public function test_recepcion_registra_un_pago_en_efectivo_desde_la_ficha_del_cobro(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion');
            $this->actingAs($recepcion);

            $charge = $this->cobro('100.00');
            $this->abrirCaja($recepcion, Site::query()->findOrFail((int) $charge->getAttribute('site_id')));

            Livewire::test(ViewCharge::class, ['record' => $charge->getRouteKey()])
                ->assertOk()
                ->callAction('registrarPago', data: [
                    'method' => 'cash',
                    'amount' => '100.00',
                ])
                ->assertHasNoActionErrors();

            $this->assertSame('paid', app(CobrosServiceProvider::chargeModel())
                ->newQuery()->withoutGlobalScopes()->findOrFail($charge->id)->status->value);
        });
    }

    public function test_una_transferencia_sin_comprobante_no_se_acepta_en_el_formulario(): void
    {
        $this->enTransaccion(function (): void {
            $this->actingAs($this->usuario('recepcion@sigcm.local', 'recepcion'));

            $charge = $this->cobro();

            Livewire::test(ViewCharge::class, ['record' => $charge->getRouteKey()])
                ->callAction('registrarPago', data: [
                    'method' => 'transfer',
                    'amount' => '100.00',
                    'reference' => 'TRF-SIN-COMPROBANTE',
                ])
                ->assertHasActionErrors();
        });
    }

    public function test_la_transferencia_con_comprobante_queda_pendiente_y_admin_la_verifica(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion');
            $admin = $this->usuario('admin@sigcm.local', 'super_admin');

            $this->actingAs($recepcion);
            $charge = $this->cobro();

            Livewire::test(ViewCharge::class, ['record' => $charge->getRouteKey()])
                ->callAction('registrarPago', data: [
                    'method' => 'transfer',
                    'amount' => '100.00',
                    'reference' => 'TRF-UI-1',
                    'receipt_path' => ['comprobantes/comprobante.jpg'],
                ])
                ->assertHasNoActionErrors();

            $payment = $charge->payments()->firstOrFail();
            $this->assertSame('pending_verification', $payment->status->value);

            $this->flushSession();
            $this->actingAs($admin);

            Livewire::test(ViewCharge::class, ['record' => $charge->getRouteKey()])
                ->callAction('verificarPago', data: ['payment_id' => $payment->id])
                ->assertHasNoActionErrors();

            $this->assertSame('completed', $payment->refresh()->status->value);
        });
    }

    public function test_recepcion_no_ve_ni_puede_verificar_su_propio_pago(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion');
            $this->actingAs($recepcion);

            $charge = $this->cobro();

            Livewire::test(ViewCharge::class, ['record' => $charge->getRouteKey()])
                ->assertActionHidden('verificarPago')
                ->assertActionHidden('rechazarPago');
        });
    }

    public function test_el_medico_no_puede_registrar_pagos(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->usuario('medico@sigcm.local', 'medico');
            $this->actingAs($medico);

            $charge = $this->cobro();

            Livewire::test(ViewCharge::class, ['record' => $charge->getRouteKey()])
                ->assertActionHidden('registrarPago')
                ->assertActionHidden('verificarPago');
        });
    }

    public function test_rechazar_exige_motivo_y_lo_guarda(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->usuario('admin@sigcm.local', 'super_admin');
            $this->actingAs($admin);

            $charge = $this->cobro();

            Livewire::test(ViewCharge::class, ['record' => $charge->getRouteKey()])
                ->callAction('registrarPago', data: [
                    'method' => 'transfer',
                    'amount' => '100.00',
                    'reference' => 'TRF-UI-2',
                    'receipt_path' => ['comprobantes/comprobante.jpg'],
                ]);

            $payment = $charge->payments()->firstOrFail();

            // Sin motivo, el formulario no deja rechazar.
            Livewire::test(ViewCharge::class, ['record' => $charge->getRouteKey()])
                ->callAction('rechazarPago', data: ['payment_id' => $payment->id])
                ->assertHasActionErrors();

            Livewire::test(ViewCharge::class, ['record' => $charge->getRouteKey()])
                ->callAction('rechazarPago', data: [
                    'payment_id' => $payment->id,
                    'reason' => 'Comprobante ilegible',
                ])
                ->assertHasNoActionErrors();

            $this->assertSame('rejected', $payment->refresh()->status->value);
            $this->assertSame('Comprobante ilegible', $payment->rejection_reason);
        });
    }

    public function test_recepcion_abre_y_cierra_la_caja_desde_la_ui(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion');
            $this->actingAs($recepcion);

            $site = Site::query()->orderBy('id')->firstOrFail();

            // Sin sede elegida en la sesión, un usuario con una sola sede puede
            // abrir igualmente: se usa su sede asignada.
            Livewire::test(ListCashSessions::class)
                ->assertOk()
                ->callAction('abrirCaja', data: ['opening_amount' => '50.00'])
                ->assertHasNoActionErrors();

            $session = CashSession::query()->where('user_id', $recepcion->id)->firstOrFail();
            $this->assertTrue($session->isOpen());
            $this->assertSame((int) $site->id, (int) $session->site_id);

            Livewire::test(ViewCashSession::class, ['record' => $session->getRouteKey()])
                ->assertOk()
                ->callAction('cerrarCaja', data: [
                    'counted_amount' => '50.00',
                ])
                ->assertHasNoActionErrors();

            $this->assertTrue($session->refresh()->isClosed());
        });
    }

    public function test_corregir_el_conteo_en_el_mismo_modal_permite_cerrar_sin_observacion_si_cuadra(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion');
            $this->actingAs($recepcion);
            $session = $this->abrirCaja($recepcion, Site::query()->orderBy('id')->firstOrFail());

            Livewire::test(ViewCashSession::class, ['record' => $session->getRouteKey()])
                ->mountAction('cerrarCaja')
                ->fillForm(['counted_amount' => '10.00'])
                ->assertFormFieldExists('counted_amount', fn ($field): bool => str_contains(
                    $field->toHtml(), __('caja.fields.counted_preview', ['amount' => '10,00'])
                ))
                ->callMountedAction()
                ->assertHasActionErrors(['notes' => 'required'])
                ->fillForm(['counted_amount' => '0.00'])
                ->assertHasNoActionErrors(['notes'])
                ->callMountedAction()
                ->assertHasNoActionErrors();

            $this->assertTrue($session->refresh()->isClosed());
            $this->assertSame(0, $session->difference_cents);
        });
    }

    public function test_cerrar_con_diferencia_sin_motivo_falla_y_con_motivo_cierra(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion');
            $this->actingAs($recepcion);

            $session = $this->abrirCaja($recepcion, Site::query()->orderBy('id')->firstOrFail());
            // Apertura 0: el esperado es el efectivo cobrado (0), así que contar
            // 45 deja una diferencia de 45.00 = 4500 centavos.

            Livewire::test(ViewCashSession::class, ['record' => $session->getRouteKey()])
                ->callAction('cerrarCaja', data: ['counted_amount' => '45.00'])
                ->assertHasActionErrors();

            Livewire::test(ViewCashSession::class, ['record' => $session->getRouteKey()])
                ->callAction('cerrarCaja', data: ['counted_amount' => '45.00', 'notes' => 'Faltaron Bs 5'])
                ->assertHasNoActionErrors();

            $session->refresh();
            $this->assertTrue($session->isClosed());
            $this->assertSame(4500, $session->difference_cents);
        });
    }

    public function test_recepcion_no_ve_las_cajas_de_otro_usuario(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion');
            $medico = $this->usuario('medico@sigcm.local', 'medico');

            $otra = CashSession::factory()->create([
                'user_id' => $medico->id,
                'site_id' => Site::query()->orderBy('id')->value('id'),
                'status' => CashSession::STATUS_OPEN,
            ]);

            $this->actingAs($recepcion);

            // El alcance de la consulta oculta la caja ajena: no existe para él.
            Livewire::test(ViewCashSession::class, ['record' => $otra->getRouteKey()])
                ->assertNotFound();
        });
    }

    public function test_el_medico_no_entra_a_cobros_ni_caja(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->usuario('medico@sigcm.local', 'medico');
            $this->actingAs($medico);

            // Puede consultar cobros (lectura) pero no la caja, que es de cajeros.
            Livewire::test(ListCharges::class)->assertOk();
            Livewire::test(ListCashSessions::class)->assertForbidden();
        });
    }

    public function test_el_reporte_de_caja_esta_limitado_a_quien_puede_ver_todas(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion');
            $admin = $this->usuario('admin@sigcm.local', 'super_admin');

            $this->actingAs($recepcion);
            Livewire::test(ListCashSessions::class)->assertTableActionHidden('exportarCaja');

            $this->flushSession();
            $this->actingAs($admin);
            Livewire::test(ListCashSessions::class)->assertTableActionVisible('exportarCaja');
        });
    }
}
