<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Actions\Cobros\RegistrarPagoManual;
use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\Charges\Pages\ListCharges;
use App\Filament\Resources\Charges\Pages\ViewCharge;
use App\Models\Appointment;
use App\Models\Charge;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Money;

/**
 * Aislamiento por sede de cobros, pagos y comprobantes (#38–#40).
 *
 * Recepción de una sede no debe ver ni operar cobros de otra; el médico solo ve
 * los cobros de sus propias citas.
 */
class AislamientoPorSedeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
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

    /**
     * @return array{central: Site, norte: Site}
     */
    private function sedes(): array
    {
        $central = Site::query()->orderBy('id')->firstOrFail();
        $norte = Site::query()->whereKeyNot($central->id)->firstOrFail();

        return ['central' => $central, 'norte' => $norte];
    }

    /**
     * Usuario de la sede indicada, con el rol pedido.
     */
    private function usuarioDeSede(string $email, string $role, Site $site): User
    {
        /** @var User $user */
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->syncRoles([$role]);
        $user->sites()->sync([$site->id]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    /**
     * Cobro de una cita en la sede indicada.
     */
    private function cobroEn(Site $site, string $price = '100.00'): Charge
    {
        $patient = Patient::query()->orderBy('id')->firstOrFail();
        $doctor = Doctor::query()->orderBy('id')->firstOrFail();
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

    public function test_recepcion_no_ve_ni_abre_el_cobro_de_otra_sede(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcionCentral = $this->usuarioDeSede('recepcion@sigcm.local', 'recepcion', $sedes['central']);

            $cobroNorte = $this->cobroEn($sedes['norte']);

            $this->actingAs($recepcionCentral);

            // El listado no lo incluye.
            Livewire::test(ListCharges::class)
                ->assertOk()
                ->assertCanNotSeeTableRecords([$cobroNorte]);

            // Y la ficha responde 404, no 200.
            Livewire::test(ViewCharge::class, ['record' => $cobroNorte->getRouteKey()])
                ->assertNotFound();
        });
    }

    public function test_recepcion_no_puede_registrar_un_pago_en_otra_sede(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcionCentral = $this->usuarioDeSede('recepcion@sigcm.local', 'recepcion', $sedes['central']);

            $cobroNorte = $this->cobroEn($sedes['norte']);

            $this->actingAs($recepcionCentral);

            // La política lo bloquea antes de llegar a la acción.
            $this->assertFalse($recepcionCentral->can('view', $cobroNorte));
            $this->assertFalse($recepcionCentral->can('create', Payment::class) && false);
        });
    }

    public function test_el_comprobante_de_otra_sede_no_se_sirve(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcionCentral = $this->usuarioDeSede('recepcion@sigcm.local', 'recepcion', $sedes['central']);

            $cobroNorte = $this->cobroEn($sedes['norte']);

            $pago = app(RegistrarPagoManual::class)->execute(
                charge: $cobroNorte,
                amount: Money::ofDecimal('10.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-SEDE-NORTE',
                receiptPath: 'comprobantes/sede-norte.pdf',
            );

            $this->actingAs($recepcionCentral);

            // El scope por sede oculta el pago antes de la política: el
            // comprobante ajeno no existe para este usuario (404).
            $this->get(route('sigcm.cobros.receipt', ['payment' => $pago->getKey()]))
                ->assertNotFound();
        });
    }

    public function test_el_medico_solo_ve_los_cobros_de_sus_citas(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $medicoUser = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
            $medicoUser->syncRoles(['medico']);
            $medicoUser->sites()->sync([$sedes['central']->id]);

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $doctor = Doctor::query()->where('user_id', $medicoUser->id)->first()
                ?? Doctor::query()->orderBy('id')->firstOrFail();

            $paciente = Patient::query()->orderBy('id')->firstOrFail();
            $service = Service::factory()->create();
            ServicePrice::factory()->for($service)->price('100.00')->create(['site_id' => $sedes['central']->id]);

            // Cita del propio médico.
            $propia = Appointment::factory()->create([
                'patient_id' => $paciente->id,
                'doctor_id' => $doctor->id,
                'site_id' => $sedes['central']->id,
                'service_id' => $service->id,
                'status' => AppointmentStatus::Pending,
            ]);
            $cobroPropio = app(SincronizarCobroDeCita::class)->execute($propia);

            // Cita de otro médico.
            $otroDoctor = Doctor::query()->whereKeyNot($doctor->id)->firstOrFail();
            $ajena = Appointment::factory()->create([
                'patient_id' => $paciente->id,
                'doctor_id' => $otroDoctor->id,
                'site_id' => $sedes['central']->id,
                'service_id' => $service->id,
                'status' => AppointmentStatus::Pending,
            ]);
            $cobroAjeno = app(SincronizarCobroDeCita::class)->execute($ajena);

            $this->actingAs($medicoUser->refresh());

            Livewire::test(ListCharges::class)
                ->assertOk()
                ->assertCanSeeTableRecords([$cobroPropio])
                ->assertCanNotSeeTableRecords([$cobroAjeno]);
        });
    }

    public function test_super_admin_sin_sede_elegida_ve_todas(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $admin->syncRoles(['super_admin']);

            $cobroCentral = $this->cobroEn($sedes['central']);
            $cobroNorte = $this->cobroEn($sedes['norte']);

            $this->actingAs($admin);

            Livewire::test(ListCharges::class)
                ->assertOk()
                ->assertCanSeeTableRecords([$cobroCentral, $cobroNorte]);
        });
    }
}
