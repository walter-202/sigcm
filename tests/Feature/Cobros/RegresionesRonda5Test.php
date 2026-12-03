<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Actions\Cobros\RegistrarPagoManual;
use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\Charges\Pages\ViewCharge;
use App\Filament\Widgets\AgendaCalendarWidget;
use App\Models\Appointment;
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
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Money;

/**
 * Regresiones de la ronda 5 de QA.
 */
class RegresionesRonda5Test extends TestCase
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

    /**
     * Médico que atiende en la sede indicada.
     */
    private function doctorEn(Site $site): Doctor
    {
        /** @var Doctor $doctor */
        $doctor = Doctor::factory()->create();
        $doctor->sites()->sync([$site->id]);

        return $doctor;
    }

    /**
     * Servicio con precio distinto en cada sede.
     */
    private function servicioConPrecios(Site $central, Site $norte): Service
    {
        $service = Service::factory()->create();
        ServicePrice::factory()->for($service)->price('100.00')->create(['site_id' => $central->id]);
        ServicePrice::factory()->for($service)->price('180.00')->create(['site_id' => $norte->id]);

        return $service;
    }

    public function test_el_calendario_crea_la_cita_en_la_sede_elegida_por_super_admin_en_todas(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->usuario('admin@sigcm.local', 'super_admin');
            $doctor = $this->doctorEn($sedes['central']);
            $doctor->sites()->sync([$sedes['central']->id, $sedes['norte']->id]);
            $service = $this->servicioConPrecios($sedes['central'], $sedes['norte']);

            $this->actingAs($admin);
            app(CurrentSite::class)->set(null);

            // Sin sede: el modal la exige y no se crea nada.
            Livewire::test(AgendaCalendarWidget::class)
                ->callAction('createAppointment', data: [
                    'patient_id' => Patient::query()->orderBy('id')->value('id'),
                    'doctor_id' => $doctor->id,
                    'service_id' => $service->id,
                    'starts_at' => '2026-12-14 09:00:00',
                    'ends_at' => '2026-12-14 09:30:00',
                    'status' => AppointmentStatus::Pending->value,
                    'reason' => 'Control sin sede',
                ])
                ->assertHasErrors(['mountedActions.0.data.site_id']);

            $this->assertSame(
                0,
                Appointment::query()->withoutGlobalScopes()->where('reason', 'Control sin sede')->count(),
                'No debe crearse la cita sin sede.',
            );

            // Con Norte, la sede que se eligió en el modal llega a la acción: la
            // cita se crea en Norte y no en la primera sede por id.
            Livewire::test(AgendaCalendarWidget::class)
                ->callAction('createAppointment', data: [
                    'patient_id' => Patient::query()->orderBy('id')->value('id'),
                    'doctor_id' => $doctor->id,
                    'site_id' => $sedes['norte']->id,
                    'service_id' => $service->id,
                    'starts_at' => '2026-12-14 11:00:00',
                    'ends_at' => '2026-12-14 11:30:00',
                    'status' => AppointmentStatus::Pending->value,
                    'reason' => 'Control en Norte',
                ]);

            $appointment = Appointment::query()->withoutGlobalScopes()
                ->where('reason', 'Control en Norte')
                ->firstOrFail();

            $this->assertSame((int) $sedes['norte']->id, (int) $appointment->getAttribute('site_id'));
        });
    }

    public function test_el_calendario_crea_el_cobro_en_la_sede_elegida_con_su_precio(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->usuario('admin@sigcm.local', 'super_admin');
            $doctor = $this->doctorEn($sedes['norte']);
            $service = $this->servicioConPrecios($sedes['central'], $sedes['norte']);

            $this->actingAs($admin);
            app(CurrentSite::class)->set(null);

            Livewire::test(AgendaCalendarWidget::class)
                ->callAction('createAppointment', data: [
                    'patient_id' => Patient::query()->orderBy('id')->value('id'),
                    'doctor_id' => $doctor->id,
                    'site_id' => $sedes['norte']->id,
                    'service_id' => $service->id,
                    'starts_at' => '2026-12-15 09:00:00',
                    'ends_at' => '2026-12-15 09:30:00',
                    'status' => AppointmentStatus::Pending->value,
                    'reason' => 'Control con cobro en Norte',
                ])
                ->assertHasNoErrors();

            $appointment = Appointment::query()->withoutGlobalScopes()
                ->where('reason', 'Control con cobro en Norte')
                ->firstOrFail();

            // El cobro lo crea la propia acción: crearlo otra vez en el test
            // escondería que la cita del calendario nace sin cobro.
            /** @var Charge $charge */
            $charge = Charge::query()->withoutGlobalScopes()
                ->where('appointment_id', $appointment->id)
                ->firstOrFail();

            $this->assertSame((int) $sedes['norte']->id, (int) $charge->getAttribute('site_id'));
            $this->assertSame(18000, (int) $charge->getAttribute('amount_cents'));
        });
    }

    public function test_recepcion_de_una_sola_sede_crea_desde_el_calendario_sin_elegir_sede(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $doctor = $this->doctorEn($sedes['central']);

            $this->actingAs($recepcion);
            app(CurrentSite::class)->set(null);

            Livewire::test(AgendaCalendarWidget::class)
                ->callAction('createAppointment', data: [
                    'patient_id' => Patient::query()->orderBy('id')->value('id'),
                    'doctor_id' => $doctor->id,
                    'starts_at' => '2026-12-16 09:00:00',
                    'ends_at' => '2026-12-16 09:30:00',
                    'status' => AppointmentStatus::Pending->value,
                    'reason' => 'Control de una sola sede',
                ])
                ->assertHasNoErrors();

            $appointment = Appointment::query()->withoutGlobalScopes()
                ->where('reason', 'Control de una sola sede')
                ->firstOrFail();

            // Su única sede asignada, sin pedirle el campo.
            $this->assertSame((int) $sedes['central']->id, (int) $appointment->getAttribute('site_id'));
        });
    }

    public function test_recepcion_no_puede_verificar_ni_ve_la_accion_en_el_pago_que_registro(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($sedes['central']->id);

            $charge = $this->cobroEn($sedes['central']);

            $payment = app(RegistrarPagoManual::class)->execute(
                charge: $charge,
                amount: Money::ofDecimal('100.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-PROPIA-RECEPCION',
                receiptPath: 'comprobantes/propia.jpg',
            );

            // La segregación de funciones es por permiso: recepción no tiene
            // `Verify:Payment`, así que no ve ni puede ejecutar la acción sobre
            // su propio pago.
            $this->assertFalse($recepcion->can('Verify:Payment'));
            $this->assertFalse($recepcion->can('verify', $payment->refresh()));

            Livewire::test(ViewCharge::class, ['record' => $charge->refresh()->getRouteKey()])
                ->assertActionHidden('verificarPago')
                ->assertActionHidden('rechazarPago');

            // Y el pago sigue esperando a otra persona.
            $this->assertSame(PaymentStatus::PendingVerification, $payment->refresh()->status);
        });
    }

    public function test_super_admin_verifica_el_pago_que_registro_y_queda_quien_lo_aprobo(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->usuario('admin@sigcm.local', 'super_admin');
            $this->actingAs($admin);
            app(CurrentSite::class)->set($sedes['central']->id);

            $charge = $this->cobroEn($sedes['central']);

            $payment = app(RegistrarPagoManual::class)->execute(
                charge: $charge,
                amount: Money::ofDecimal('100.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-PROPIA-ADMIN',
                receiptPath: 'comprobantes/admin.jpg',
            );

            $this->assertTrue($admin->can('Verify:Payment'));

            Livewire::test(ViewCharge::class, ['record' => $charge->refresh()->getRouteKey()])
                ->assertActionVisible('verificarPago')
                ->callAction('verificarPago', data: ['payment_id' => $payment->id])
                ->assertHasNoActionErrors();

            $payment->refresh();

            $this->assertSame(PaymentStatus::Completed, $payment->status);
            $this->assertSame((int) $admin->id, (int) $payment->getAttribute('verified_by'));
        });
    }

    /**
     * Cobro de una cita en la sede indicada, con precio propio de la sede.
     */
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
}
