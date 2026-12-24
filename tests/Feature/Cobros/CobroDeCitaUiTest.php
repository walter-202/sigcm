<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\Pages\CreateAppointment;
use App\Filament\Resources\Appointments\Pages\ViewAppointment;
use App\Models\Appointment;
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
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Alta de cita desde el formulario real de Filament (#38).
 */
class CobroDeCitaUiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');

        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'America/La_Paz'));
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

    private function recepcion(): User
    {
        $user = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $user->syncRoles(['recepcion']);

        return $user;
    }

    private function datosCita(Service $service): array
    {
        $patient = Patient::factory()->create();
        $doctor = Doctor::factory()->create();

        return [
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'service_id' => $service->id,
            'starts_at' => '2026-12-14 09:00:00',
            'ends_at' => '2026-12-14 09:45:00',
            'status' => AppointmentStatus::Pending->value,
            'reason' => 'Consulta de control',
        ];
    }

    public function test_crear_una_cita_desde_el_formulario_genera_su_cobro(): void
    {
        $this->enTransaccion(function (): void {
            $this->actingAs($this->recepcion());

            $site = Site::query()->orderBy('id')->firstOrFail();
            $service = Service::factory()->de45Minutos()->create();
            ServicePrice::factory()->for($service)->price('150.00')->create(['site_id' => $site->id]);

            Livewire::test(CreateAppointment::class)
                ->fillForm($this->datosCita($service))
                ->call('create')
                ->assertHasNoFormErrors();

            $appointment = Appointment::query()->where('service_id', $service->id)->latest('id')->firstOrFail();

            $this->assertSame($service->id, (int) $appointment->getAttribute('service_id'));

            $charge = Charge::query()->where('appointment_id', $appointment->id)->first();

            $this->assertInstanceOf(Charge::class, $charge, 'La cita creada debe tener cobro.');
            $this->assertSame(15000, (int) $charge->getAttribute('amount_cents'));
        });
    }

    public function test_el_formulario_muestra_el_selector_de_servicio_y_la_duracion_del_precio(): void
    {
        $this->enTransaccion(function (): void {
            $this->actingAs($this->recepcion());

            $site = Site::query()->orderBy('id')->firstOrFail();
            $service = Service::factory()->de45Minutos()->create(['name' => 'Consulta nutricional']);
            ServicePrice::factory()->for($service)->price('95.50')->create(['site_id' => $site->id]);

            // El selector existe y ofrece el servicio activo.
            $component = Livewire::test(CreateAppointment::class)
                ->assertFormFieldExists('service_id');

            // El cambio de servicio actualiza la hora de fin con la duración.
            $component->fillForm(['service_id' => $service->id]);

            $component->set('data.starts_at', '2026-12-14 09:00:00');
            $component->set('data.service_id', null);
            $component->set('data.service_id', $service->id);

            $this->assertSame('2026-12-14 09:45:00', $component->get('data.ends_at'));
        });
    }

    public function test_un_servicio_sin_precio_para_la_sede_crea_la_cita_sin_cobro_y_avisa(): void
    {
        $this->enTransaccion(function (): void {
            $this->actingAs($this->recepcion());

            $service = Service::factory()->create();
            // Sin ServicePrice: no hay precio vigente.

            Livewire::test(CreateAppointment::class)
                ->fillForm($this->datosCita($service))
                ->call('create')
                ->assertHasNoFormErrors()
                ->assertNotified();

            $appointment = Appointment::query()->where('service_id', $service->id)->latest('id')->firstOrFail();

            $this->assertSame(0, Charge::query()->where('appointment_id', $appointment->id)->count());

            Livewire::test(ViewAppointment::class, ['record' => $appointment->getRouteKey()])
                ->assertOk()
                ->assertSee('Sin cobro')
                ->assertDontSee('caja.charges.no_charge');
        });
    }

    public function test_la_ficha_de_la_cita_muestra_servicio_y_estado_de_cobro(): void
    {
        $this->enTransaccion(function (): void {
            $this->actingAs($this->recepcion());

            $site = Site::query()->orderBy('id')->firstOrFail();
            $service = Service::factory()->create(['name' => 'Consulta dermatológica']);
            ServicePrice::factory()->for($service)->price('120.00')->create(['site_id' => $site->id]);

            Livewire::test(CreateAppointment::class)
                ->fillForm($this->datosCita($service))
                ->call('create')
                ->assertHasNoFormErrors();

            $appointment = Appointment::query()->where('service_id', $service->id)->latest('id')->firstOrFail();

            Livewire::test(ViewAppointment::class, ['record' => $appointment->getRouteKey()])
                ->assertOk()
                ->assertSee('Consulta dermatológica')
                ->assertSee('Bs 120,00');
        });
    }
}
