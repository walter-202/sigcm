<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Actions\Cobros\AbrirCaja;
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
use App\Models\Prescription;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Money;

/**
 * Regresiones de la ronda 3 de QA (#37–#40).
 */
class RegresionesRonda3Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');

        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'America/La_Paz'));
        Storage::fake('local');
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

    private function usuario(string $email, string $role, ?Site $site = null): User
    {
        /** @var User $user */
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->syncRoles([$role]);

        if ($site !== null) {
            $user->sites()->sync([$site->id]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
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

    public function test_recepcion_de_una_sola_sede_crea_la_cita_en_su_sede_y_cobra_su_precio(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $norte = $sedes['norte'];

            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $norte);
            $this->actingAs($recepcion);

            $patient = Patient::factory()->create();
            $doctor = Doctor::factory()->create();
            $doctor->sites()->sync([$sedes['norte']->id]);

            $service = Service::factory()->create();
            ServicePrice::factory()->for($service)->price('100.00')->create(['site_id' => $sedes['central']->id]);
            ServicePrice::factory()->for($service)->price('180.00')->create(['site_id' => $norte->id]);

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
                ->assertHasNoFormErrors();

            $appointment = Appointment::query()->withoutGlobalScopes()
                ->where('service_id', $service->id)->latest('id')->firstOrFail();

            $this->assertSame((int) $norte->id, (int) $appointment->getAttribute('site_id'));

            $charge = Charge::query()->withoutGlobalScopes()
                ->where('appointment_id', $appointment->id)->firstOrFail();

            $this->assertSame((int) $norte->id, (int) $charge->getAttribute('site_id'));
            // El precio congelado es el de Sede Norte, no el de Central.
            $this->assertSame(18000, (int) $charge->getAttribute('amount_cents'));
        });
    }

    public function test_una_referencia_duplicada_da_un_error_claro_y_no_un_500(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $this->actingAs($recepcion);

            $primero = $this->cobroEn($sedes['central']);
            Storage::disk('local')->put('comprobantes/a.jpg', 'x');
            Storage::disk('local')->put('comprobantes/b.jpg', 'x');

            Livewire::test(ViewCharge::class, ['record' => $primero->getRouteKey()])
                ->callAction('registrarPago', data: [
                    'method' => 'transfer',
                    'amount' => '50.00',
                    'reference' => 'TRF-QA-97B-001',
                    'receipt_path' => ['comprobantes/a.jpg'],
                ])
                ->assertHasNoActionErrors();

            $segundo = $this->cobroEn($sedes['central'], '200.00');

            Livewire::test(ViewCharge::class, ['record' => $segundo->getRouteKey()])
                ->callAction('registrarPago', data: [
                    'method' => 'transfer',
                    'amount' => '20.00',
                    // Distinta capitalización y espacios: sigue siendo la misma.
                    'reference' => '  trf-qa-97b-001 ',
                    'receipt_path' => ['comprobantes/b.jpg'],
                ])
                // El modal queda abierto con una notificación de peligro y sin 500.
                ->assertNotified(__('caja.errors.duplicate_reference'));

            // Solo se creó el primero y el comprobante rechazado no queda huérfano.
            $this->assertSame(1, Payment::query()->withoutGlobalScopes()->count());
            Storage::disk('local')->assertMissing('comprobantes/b.jpg');
        });
    }

    public function test_abrir_caja_rechaza_un_monto_inicial_negativo(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $this->actingAs($recepcion);

            Livewire::test(ListCashSessions::class)
                ->callAction('abrirCaja', data: ['opening_amount' => '-50'])
                ->assertHasActionErrors();

            $this->assertSame(0, CashSession::query()->count());
        });
    }

    public function test_cerrar_caja_rechaza_un_conteo_negativo(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $this->actingAs($recepcion);

            $session = app(AbrirCaja::class)
                ->execute((int) $recepcion->id, (int) $sedes['central']->id);

            Livewire::test(ViewCashSession::class, ['record' => $session->getRouteKey()])
                ->callAction('cerrarCaja', data: ['counted_amount' => '-20', 'notes' => 'Prueba'])
                ->assertHasActionErrors();

            $this->assertTrue($session->refresh()->isOpen());
        });
    }

    public function test_la_ficha_de_caja_muestra_cerrada_tras_cerrar(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $this->actingAs($recepcion);

            $session = app(AbrirCaja::class)
                ->execute((int) $recepcion->id, (int) $sedes['central']->id, Money::ofDecimal('50.00'));

            Livewire::test(ViewCashSession::class, ['record' => $session->getRouteKey()])
                ->callAction('cerrarCaja', data: ['counted_amount' => '50.00'])
                ->assertHasNoActionErrors();

            Livewire::test(ViewCashSession::class, ['record' => $session->refresh()->getRouteKey()])
                ->assertOk()
                ->assertSee(__('caja.session_states.closed'))
                ->assertActionHidden('cerrarCaja');
        });
    }

    public function test_un_invitado_al_comprobante_va_al_login_y_no_rompe(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $cobro = $this->cobroEn($sedes['central']);

            $pago = app(RegistrarPagoManual::class)->execute(
                charge: $cobro,
                amount: Money::ofDecimal('10.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-ANON',
                receiptPath: 'comprobantes/anon.jpg',
            );

            auth()->logout();

            $this->get(route('sigcm.cobros.receipt', ['payment' => $pago->getKey()]))
                ->assertRedirect(Filament::getPanel('admin')->getLoginUrl());
        });
    }

    public function test_un_invitado_a_la_receta_va_al_login_y_no_rompe(): void
    {
        $this->enTransaccion(function (): void {
            $prescription = Prescription::query()->orderBy('id')->firstOrFail();

            auth()->logout();

            $this->get(route('sigcm.print.prescription', ['prescription' => $prescription]))
                ->assertRedirect(Filament::getPanel('admin')->getLoginUrl());
        });
    }
}
