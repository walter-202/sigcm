<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Actions\Cobros\AbrirCaja;
use App\Actions\Cobros\CerrarCaja;
use App\Actions\Cobros\RegistrarPagoManual;
use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\Pages\CreateAppointment;
use App\Filament\Resources\CashSessions\Pages\ListCashSessions;
use App\Filament\Resources\CashSessions\Pages\ViewCashSession;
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
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Money;

/**
 * Regresiones de la ronda 4 de QA.
 */
class RegresionesRonda4Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');

        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'America/La_Paz'));
        Storage::fake('local');
        app(CurrentSite::class)->set(null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(CurrentSite::class)->set(null);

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
            app(CurrentSite::class)->set(null);
            $connection->rollBack();
        }
    }

    /**
     * @return array{central: Site, norte: Site}
     */
    private function sedes(): array
    {
        $central = Site::query()->orderBy('id')->firstOrFail();
        $norte = Site::query()->whereKeyNot($central->id)->firstOrFail();

        return ['central' => $central, 'norte' => $norte];
    }

    private function usuario(string $email, string $role, ?Site $site = null): User
    {
        /** @var User $user */
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->syncRoles([$role]);
        $user->sites()->sync($site === null ? [] : [$site->id]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function cobroEn(Site $site, string $price = '100.00'): Charge
    {
        $service = Service::factory()->create();
        ServicePrice::factory()->for($service)->price($price)->create(['site_id' => $site->id]);

        $appointment = Appointment::factory()->create([
            'patient_id' => Patient::query()->orderBy('id')->value('id'),
            'doctor_id' => Doctor::query()->orderBy('id')->value('id'),
            'site_id' => $site->id,
            'service_id' => $service->id,
            'status' => AppointmentStatus::Pending,
        ]);

        return app(SincronizarCobroDeCita::class)->execute($appointment);
    }

    public function test_super_admin_en_todas_debe_elegir_sede_al_crear_cita(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->usuario('admin@sigcm.local', 'super_admin');
            $this->actingAs($admin);
            app(CurrentSite::class)->set(null);

            $patient = Patient::factory()->create();
            $doctor = Doctor::factory()->create();
            $doctor->sites()->sync([$sedes['norte']->id]);

            $service = Service::factory()->create();
            ServicePrice::factory()->for($service)->price('100.00')->create(['site_id' => $sedes['central']->id]);
            ServicePrice::factory()->for($service)->price('180.00')->create(['site_id' => $sedes['norte']->id]);

            // Sin sede: error de validación, no alta silenciosa en la primera.
            Livewire::test(CreateAppointment::class)
                ->fillForm([
                    'patient_id' => $patient->id,
                    'doctor_id' => $doctor->id,
                    'service_id' => $service->id,
                    'starts_at' => '2026-12-14 09:00:00',
                    'ends_at' => '2026-12-14 09:30:00',
                    'status' => AppointmentStatus::Pending->value,
                    'reason' => 'Control',
                ])
                ->call('create')
                ->assertHasFormErrors(['site_id']);

            $this->assertSame(0, Appointment::query()->withoutGlobalScopes()->where('service_id', $service->id)->count());

            // Con Norte: la cita y el cobro van a Norte con el precio de Norte.
            Livewire::test(CreateAppointment::class)
                ->fillForm([
                    'patient_id' => $patient->id,
                    'doctor_id' => $doctor->id,
                    'site_id' => $sedes['norte']->id,
                    'service_id' => $service->id,
                    'starts_at' => '2026-12-14 09:00:00',
                    'ends_at' => '2026-12-14 09:30:00',
                    'status' => AppointmentStatus::Pending->value,
                    'reason' => 'Control',
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $appointment = Appointment::query()->withoutGlobalScopes()
                ->where('service_id', $service->id)->latest('id')->firstOrFail();
            $charge = Charge::query()->withoutGlobalScopes()
                ->where('appointment_id', $appointment->id)->firstOrFail();

            $this->assertSame((int) $sedes['norte']->id, (int) $appointment->getAttribute('site_id'));
            $this->assertSame((int) $sedes['norte']->id, (int) $charge->getAttribute('site_id'));
            $this->assertSame(18000, (int) $charge->getAttribute('amount_cents'));
        });
    }

    public function test_no_se_puede_registrar_un_pago_en_un_cobro_ya_pagado(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->usuario('admin@sigcm.local', 'super_admin');
            $this->actingAs($admin);
            app(CurrentSite::class)->set($sedes['central']->id);

            $cobro = $this->cobroEn($sedes['central'], '50.00');
            $cobro->recordPayment(Money::ofDecimal('50.00'));

            Livewire::test(ViewCharge::class, ['record' => $cobro->refresh()->getRouteKey()])
                ->assertActionHidden('registrarPago')
                ->assertActionHidden('verificarPago');

            $this->expectException(\InvalidArgumentException::class);

            app(RegistrarPagoManual::class)->execute(
                charge: $cobro->refresh(),
                amount: Money::ofDecimal('10.00'),
                method: PaymentMethod::Cash,
            );
        });
    }

    public function test_no_se_puede_registrar_un_pago_en_un_cobro_anulado(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->usuario('admin@sigcm.local', 'super_admin');
            $this->actingAs($admin);
            app(CurrentSite::class)->set($sedes['central']->id);

            $cobro = $this->cobroEn($sedes['central'], '50.00');
            $cobro->void('Cita cancelada');

            Livewire::test(ViewCharge::class, ['record' => $cobro->refresh()->getRouteKey()])
                ->assertActionHidden('registrarPago');

            $this->expectException(\InvalidArgumentException::class);

            app(RegistrarPagoManual::class)->execute(
                charge: $cobro->refresh(),
                amount: Money::ofDecimal('10.00'),
                method: PaymentMethod::Cash,
            );
        });
    }

    public function test_no_se_puede_registrar_un_pago_cuando_uno_pendiente_ya_cubre_el_saldo(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->usuario('admin@sigcm.local', 'super_admin');
            $this->actingAs($admin);
            app(CurrentSite::class)->set($sedes['central']->id);

            $cobro = $this->cobroEn($sedes['central'], '50.00');

            // Transferencia pendiente de verificación por el total: otro pago
            // duplicaría el dinero aunque el cobro siga «abierto».
            app(RegistrarPagoManual::class)->execute(
                charge: $cobro,
                amount: Money::ofDecimal('50.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-CUBRE-TODO',
                receiptPath: 'comprobantes/cubre.jpg',
            );

            Livewire::test(ViewCharge::class, ['record' => $cobro->refresh()->getRouteKey()])
                ->assertActionHidden('registrarPago');
        });
    }

    public function test_el_detalle_de_caja_no_muestra_encabezados_en_ingles(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->usuario('admin@sigcm.local', 'super_admin');
            $this->actingAs($admin);
            app(CurrentSite::class)->set($sedes['central']->id);

            $session = app(AbrirCaja::class)
                ->execute((int) $admin->id, (int) $sedes['central']->id);

            Livewire::test(ViewCashSession::class, ['record' => $session->getRouteKey()])
                ->assertOk()
                ->assertSee(__('caja.section_payments'))
                ->assertDontSee('Payments');
        });
    }

    public function test_el_detalle_de_una_caja_de_norte_muestra_su_efectivo_con_central_elegida(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->usuario('admin@sigcm.local', 'super_admin');
            $cajero = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['norte']);

            // Caja de Norte con 20.00 cobrados en efectivo sobre apertura 50.00.
            $session = app(AbrirCaja::class)->execute(
                (int) $cajero->id,
                (int) $sedes['norte']->id,
                Money::ofDecimal('50.00'),
            );

            $cobro = $this->cobroEn($sedes['norte'], '20.00');

            $this->actingAs($cajero);
            app(RegistrarPagoManual::class)->execute(
                charge: $cobro,
                amount: Money::ofDecimal('20.00'),
                method: PaymentMethod::Cash,
            );

            $this->actingAs($admin);

            // Con Central elegida la caja de Norte no existe (404), igual que un
            // cobro ajeno; en «Todas» se ve y muestra el efectivo real, no cero.
            app(CurrentSite::class)->set($sedes['central']->id);
            Livewire::test(ViewCashSession::class, ['record' => $session->getRouteKey()])->assertNotFound();

            app(CurrentSite::class)->set(null);
            Livewire::test(ViewCashSession::class, ['record' => $session->getRouteKey()])
                ->assertOk()
                ->assertSee('20,00');

            // El cierre se hace con Central elegida y congela 7000/7000/0.
            app(CurrentSite::class)->set($sedes['central']->id);

            $closed = app(CerrarCaja::class)->execute(
                session: $session,
                counted: Money::ofDecimal('70.00'),
                closedBy: (int) $admin->id,
            );

            $this->assertSame(7000, (int) $closed->expected_cash_cents);
            $this->assertSame(0, (int) $closed->difference_cents);

            app(CurrentSite::class)->set(null);
            Livewire::test(ViewCashSession::class, ['record' => $closed->getRouteKey()])
                ->assertOk()
                ->assertSee('70,00');
        });
    }

    public function test_el_alcance_de_la_caja_sigue_la_sede_elegida(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->usuario('admin@sigcm.local', 'super_admin');
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['norte']);

            $cajaNorte = app(AbrirCaja::class)->execute((int) $recepcion->id, (int) $sedes['norte']->id);

            $this->actingAs($admin);

            // Con Norte elegida, la ficha responde.
            app(CurrentSite::class)->set($sedes['norte']->id);
            Livewire::test(ViewCashSession::class, ['record' => $cajaNorte->getRouteKey()])->assertOk();

            // Con Central elegida no existe para él (mismo criterio que cobros).
            app(CurrentSite::class)->set($sedes['central']->id);
            Livewire::test(ViewCashSession::class, ['record' => $cajaNorte->getRouteKey()])->assertNotFound();

            // En «Todas» vuelve a estar visible.
            app(CurrentSite::class)->set(null);
            Livewire::test(ViewCashSession::class, ['record' => $cajaNorte->getRouteKey()])->assertOk();
        });
    }

    public function test_una_caja_con_apertura_cero_es_valida_y_menos_uno_no(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($sedes['central']->id);

            // Apertura 0: permitida.
            Livewire::test(ListCashSessions::class)
                ->callAction('abrirCaja', data: ['opening_amount' => '0'])
                ->assertHasNoActionErrors();

            $this->assertSame(1, CashSession::query()->where('opening_cents', 0)->count());

            // −1: rechazada con el mismo usuario en otra sede.
            $recepcion->sites()->sync([$sedes['central']->id, $sedes['norte']->id]);
            app(CurrentSite::class)->set($sedes['norte']->id);

            Livewire::test(ListCashSessions::class)
                ->callAction('abrirCaja', data: ['opening_amount' => '-1'])
                ->assertHasActionErrors();

            $this->assertSame(0, CashSession::query()->where('opening_cents', '<', 0)->count());
        });
    }
}
