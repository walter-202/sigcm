<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Actions\Cobros\AbrirCaja;
use App\Actions\Cobros\RegistrarPagoManual;
use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Enums\AppointmentStatus;
use App\Enums\ConsultationStatus;
use App\Filament\Resources\Appointments\Pages\CreateAppointment;
use App\Filament\Resources\Appointments\Pages\EditAppointment;
use App\Filament\Resources\CashSessions\Pages\ViewCashSession;
use App\Filament\Resources\Charges\ChargeResource;
use App\Filament\Resources\Charges\Pages\ListCharges;
use App\Filament\Resources\Charges\Pages\ViewCharge;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Filament\Resources\MedicalConsultations\Pages\ViewMedicalConsultation;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Models\Appointment;
use App\Models\Charge;
use App\Models\ConsultationDiagnosis;
use App\Models\Doctor;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use App\Models\User;
use App\Support\Cobros\ChargeShortcutAction;
use App\Support\Security\SignatureReauthGuard;
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\AgendaDePrueba;
use Tests\TestCase;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Money;

/**
 * P0 de operación de cobros: P0-A (paciente en la lista y acciones «Cobrar»),
 * P0-B (recibo imprimible) y P0-C (cobrar toda atención).
 */
class OperacionP0Test extends TestCase
{
    private Site $site;

    private User $recepcion;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');

        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'America/La_Paz'));

        $this->site = Site::query()->orderBy('id')->firstOrFail();
        $this->recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $this->recepcion->syncRoles(['recepcion']);
        $this->recepcion->sites()->sync([$this->site->getKey()]);

        session([CurrentSite::SESSION_KEY => (int) $this->site->getKey()]);

        DB::connection('pgsql')->beginTransaction();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::connection('pgsql')->rollBack();
        DB::purge('pgsql');

        parent::tearDown();
    }

    private function cobroDeCita(Patient $patient, string $price = '100.00'): Charge
    {
        $doctor = Doctor::query()->orderBy('id')->firstOrFail();
        $service = Service::factory()->create();
        ServicePrice::factory()->for($service)->price($price)->create(['site_id' => $this->site->id]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'site_id' => $this->site->id,
            'service_id' => $service->id,
            'status' => AppointmentStatus::Pending,
            ...AgendaDePrueba::paraCobro((int) $doctor->getKey()),
        ]);

        return app(SincronizarCobroDeCita::class)->execute($appointment);
    }

    public function test_las_citas_de_cobro_saltan_el_solapamiento_y_admiten_franjas_contiguas(): void
    {
        $doctor = Doctor::factory()->create();
        Appointment::factory()->create([
            'doctor_id' => $doctor->getKey(),
            'starts_at' => '2026-12-11 09:00:00',
            'ends_at' => '2026-12-11 09:45:00',
            'status' => AppointmentStatus::Confirmed,
        ]);

        $this->assertSame([
            'starts_at' => '2026-12-11 09:45:00',
            'ends_at' => '2026-12-11 10:30:00',
        ], AgendaDePrueba::paraCobro((int) $doctor->getKey()));

        $this->assertSame('2026-12-11 10:15:00', AgendaDePrueba::intervaloLibre(
            (int) $doctor->getKey(), '2026-12-11 09:30:00', 45,
        )['starts_at']);
    }

    private function pacienteConApellido(string $apellido): Patient
    {
        return Patient::factory()->create([
            'first_names' => 'Ana',
            'last_names' => $apellido,
            'document_number' => (string) random_int(1000000, 9999999),
        ]);
    }

    // ── P0-A ────────────────────────────────────────────────────────────────

    public function test_p0a_la_lista_de_cobros_muestra_paciente_y_busca_por_apellido(): void
    {
        $patient = $this->pacienteConApellido('Rojas Quispe');
        $charge = $this->cobroDeCita($patient);

        $this->actingAs($this->recepcion);

        Livewire::test(ListCharges::class)
            ->assertOk()
            ->assertSee($patient->full_name)
            ->assertSee((string) $patient->document_number)
            ->searchTable('Rojas')
            ->assertCanSeeTableRecords([$charge]);
    }

    public function test_p0a_la_lista_de_cobros_busca_por_ci(): void
    {
        $patient = $this->pacienteConApellido('Vargas');
        $patient->forceFill(['document_number' => '7654321'])->save();

        $charge = $this->cobroDeCita($patient);
        $otro = $this->cobroDeCita($this->pacienteConApellido('Nadie'));

        $this->actingAs($this->recepcion);

        Livewire::test(ListCharges::class)
            ->searchTable('7654321')
            ->assertCanSeeTableRecords([$charge])
            ->assertCanNotSeeTableRecords([$otro]);
    }

    public function test_p0a_el_detalle_muestra_paciente_ci_cita_medico_y_servicio(): void
    {
        $patient = $this->pacienteConApellido('Mendoza');
        $charge = $this->cobroDeCita($patient);
        $appointment = $charge->appointment;
        $service = Service::query()->findOrFail((int) $charge->getAttribute('service_id'));

        $this->actingAs($this->recepcion);

        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->assertOk()
            ->assertSee($patient->full_name)
            ->assertSee((string) $patient->document_number)
            ->assertSee((string) $appointment->doctor?->full_name)
            ->assertSee((string) $service->name);
    }

    public function test_p0a_la_ficha_del_paciente_ofrece_cobrar_si_hay_cobro_abierto(): void
    {
        $patient = $this->pacienteConApellido('Apaza');
        $charge = $this->cobroDeCita($patient);

        $this->actingAs($this->recepcion);

        Livewire::test(ViewPatient::class, ['record' => $patient->getKey()])
            ->assertOk()
            ->assertActionVisible('cobrar')
            ->assertActionHasLabel('cobrar', 'Cobrar')
            ->assertActionHasUrl('cobrar', ChargeResource::getUrl('view', [
                'record' => $charge->getKey(),
            ]));
    }

    public function test_el_acceso_al_cobro_desde_paciente_y_cita_refleja_los_permisos(): void
    {
        $patient = $this->pacienteConApellido('Prueba');
        $charge = $this->cobroDeCita($patient);
        $appointment = Appointment::query()->findOrFail($charge->appointment_id);
        $doctor = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
        $doctor->syncRoles(['medico']);
        $doctor->sites()->sync([$this->site->id]);
        $this->actingAs($doctor);

        foreach ([
            ChargeShortcutAction::forPatient()->record($patient),
            ChargeShortcutAction::forAppointment()->record($appointment),
        ] as $action) {
            $this->assertTrue($action->isVisible());
            $this->assertSame('Ver cobro', $action->getLabel());
            $this->assertSame(ChargeResource::getUrl('view', ['record' => $charge]), $action->getUrl());
        }

        $doctor->syncRoles([]);
        $this->assertFalse(ChargeShortcutAction::forPatient()->record($patient)->isVisible());
        $this->assertFalse(ChargeShortcutAction::forAppointment()->record($appointment)->isVisible());
    }

    public function test_p0a_la_accion_cobrar_desaparece_si_el_cobro_ya_se_pago(): void
    {
        $patient = $this->pacienteConApellido('Choque');
        $charge = $this->cobroDeCita($patient);
        $charge->forceFill(['status' => 'paid', 'paid_amount_cents' => 10000, 'paid_at' => now()])->save();

        $this->actingAs($this->recepcion);

        Livewire::test(ViewPatient::class, ['record' => $patient->getKey()])
            ->assertActionHidden('cobrar');
    }

    // ── P0-B ────────────────────────────────────────────────────────────────

    public function test_p0b_el_recibo_en_efectivo_muestra_sede_paciente_y_correlativo(): void
    {
        $patient = $this->pacienteConApellido('Flores');
        $charge = $this->cobroDeCita($patient, '150.00');

        $this->actingAs($this->recepcion);
        app(AbrirCaja::class)->execute((int) $this->recepcion->id, (int) $this->site->getKey());

        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->callAction('registrarPago', data: [
                'method' => PaymentMethod::Cash->value,
                'amount' => '150.00',
            ]);

        $payment = Payment::query()->where('charge_id', $charge->getKey())->firstOrFail();

        $response = $this->get(route('sigcm.cobros.payment_receipt', ['payment' => $payment->getKey()]))
            ->assertOk();

        $html = (string) $response->getContent();

        $this->assertStringContainsString($this->site->name, $html);
        $this->assertStringContainsString($patient->full_name, $html);
        $this->assertStringContainsString((string) $patient->document_number, $html);
        $this->assertStringContainsString('REC-'.$this->site->getKey().'-', $html);
        $this->assertStringContainsString('150,00', $html);
        $this->assertStringContainsString($this->recepcion->name, $html);

        // El número se persiste: dos impresiones muestran el mismo correlativo.
        $numero = (string) $payment->refresh()->getAttribute('receipt_number');
        $this->assertNotSame('', $numero);
        $this->get(route('sigcm.cobros.payment_receipt', ['payment' => $payment->getKey()]))
            ->assertSee($numero);
    }

    public function test_p0b_una_transferencia_pendiente_indica_pendiente_de_verificacion(): void
    {
        $patient = $this->pacienteConApellido('Gutierrez');
        $charge = $this->cobroDeCita($patient, '80.00');

        Storage::fake('local');
        Storage::disk('local')->put('comprobantes/transferencia.jpg', 'comprobante');

        $payment = app(RegistrarPagoManual::class)->execute(
            charge: $charge,
            amount: Money::ofDecimal('80.00'),
            method: PaymentMethod::Transfer,
            reference: 'TRF-PENDIENTE-1',
            receiptPath: 'comprobantes/transferencia.jpg',
        );

        $this->actingAs($this->recepcion);

        $this->get(route('sigcm.cobros.payment_receipt', ['payment' => $payment->getKey()]))
            ->assertOk()
            ->assertSee(__('caja.receipt.pending_title'))
            ->assertSee(__('caja.receipt.pending_body'));
    }

    public function test_p0b_un_pago_rechazado_no_se_imprime(): void
    {
        $patient = $this->pacienteConApellido('Lopez');
        $charge = $this->cobroDeCita($patient);

        $payment = Payment::query()->create([
            'charge_id' => $charge->getKey(),
            'site_id' => $this->site->getKey(),
            'status' => PaymentStatus::Rejected,
            'method' => PaymentMethod::Transfer,
            'currency' => 'BOB',
            'amount_cents' => 8000,
            'registered_by' => $this->recepcion->id,
        ]);

        $this->actingAs($this->recepcion);

        $this->get(route('sigcm.cobros.payment_receipt', ['payment' => $payment->getKey()]))
            ->assertNotFound();
    }

    public function test_p0b_otra_sede_no_puede_ver_el_recibo_y_el_medico_tampoco(): void
    {
        $patient = $this->pacienteConApellido('Soto');
        $charge = $this->cobroDeCita($patient, '50.00');

        $this->actingAs($this->recepcion);
        app(AbrirCaja::class)->execute((int) $this->recepcion->id, (int) $this->site->getKey());

        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->callAction('registrarPago', data: [
                'method' => PaymentMethod::Cash->value,
                'amount' => '50.00',
            ]);

        $payment = \App\Models\Payment::query()->where('charge_id', $charge->getKey())->firstOrFail();

        $this->view('filament.components.charge-payments-modal', ['payments' => [$payment]])
            ->assertSee(__('caja.actions.print_receipt'))
            ->assertSee(ViewCharge::receiptUrl($payment));

        $otraSede = Site::query()->whereKeyNot($this->site->getKey())->firstOrFail();
        $usuarioOtraSede = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $usuarioOtraSede->sites()->sync([$otraSede->getKey()]);
        session([CurrentSite::SESSION_KEY => (int) $otraSede->getKey()]);

        $this->actingAs($usuarioOtraSede)
            ->get(route('sigcm.cobros.payment_receipt', ['payment' => $payment->getKey()]))
            ->assertNotFound();

        $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
        $medico->syncRoles(['medico']);
        $medico->sites()->sync([$this->site->getKey()]);
        session([CurrentSite::SESSION_KEY => (int) $this->site->getKey()]);

        $this->actingAs($medico)
            ->get(route('sigcm.cobros.payment_receipt', ['payment' => $payment->getKey()]))
            ->assertForbidden();

        $this->view('filament.components.charge-payments-modal', ['payments' => [$payment]])
            ->assertSee('#'.$payment->getKey())
            ->assertDontSee(__('caja.actions.print_receipt'))
            ->assertDontSee(ViewCharge::receiptUrl($payment));
    }

    public function test_p0b_el_toast_del_pago_trae_el_boton_de_recibo(): void
    {
        $patient = $this->pacienteConApellido('Ramos');
        $charge = $this->cobroDeCita($patient, '60.00');

        $this->actingAs($this->recepcion);
        app(AbrirCaja::class)->execute((int) $this->recepcion->id, (int) $this->site->getKey());

        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->callAction('registrarPago', data: [
                'method' => PaymentMethod::Cash->value,
                'amount' => '60.00',
            ]);

        $payment = Payment::query()->where('charge_id', $charge->getKey())->firstOrFail();

        // El enlace del recibo se construye con el pago recién registrado.
        $this->assertSame(
            route('sigcm.cobros.payment_receipt', ['payment' => $payment->getKey()]),
            ViewCharge::receiptUrl($payment),
        );
    }

    public function test_p0b_la_vista_de_caja_enlaza_el_recibo_de_cada_pago(): void
    {
        $patient = $this->pacienteConApellido('Arias');
        $charge = $this->cobroDeCita($patient, '40.00');

        $this->actingAs($this->recepcion);
        $session = app(AbrirCaja::class)->execute((int) $this->recepcion->id, (int) $this->site->getKey());

        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->callAction('registrarPago', data: [
                'method' => PaymentMethod::Cash->value,
                'amount' => '40.00',
            ]);

        $payment = Payment::query()->where('charge_id', $charge->getKey())->firstOrFail();

        Livewire::test(ViewCashSession::class, [
            'record' => $session->getKey(),
        ])
            ->assertOk()
            ->assertSee(route('sigcm.cobros.payment_receipt', ['payment' => $payment->getKey()]));
    }

    // ── P0-C ────────────────────────────────────────────────────────────────

    public function test_p0c_nuevo_cobro_manual_congela_el_precio_de_la_sede_activa(): void
    {
        $patient = $this->pacienteConApellido('Quisbert');
        $service = Service::factory()->create(['name' => 'Consulta general']);
        ServicePrice::factory()->for($service)->price('120.00')->create(['site_id' => $this->site->id]);

        $this->actingAs($this->recepcion);

        Livewire::test(ListCharges::class)
            ->callAction('nuevoCobro', data: [
                'patient_id' => $patient->getKey(),
                'service_id' => $service->getKey(),
            ])
            ->assertHasNoActionErrors();

        $charge = Charge::query()
            ->where('payable_type', Patient::class)
            ->where('payable_id', $patient->getKey())
            ->where('service_id', $service->getKey())
            ->firstOrFail();

        $this->assertSame(12000, (int) $charge->getAttribute('amount_cents'));
        $this->assertSame($this->site->getKey(), (int) $charge->getAttribute('site_id'));
    }

    public function test_p0c_nuevo_cobro_exige_una_sede_concreta(): void
    {
        $patient = $this->pacienteConApellido('SinSede');
        $service = Service::factory()->create();
        ServicePrice::factory()->for($service)->price('100.00')->create(['site_id' => $this->site->id]);

        $this->actingAs($this->recepcion);
        session()->forget(CurrentSite::SESSION_KEY);

        // `super_admin` en «Todas» no tiene sede resoluble: la acción debe pedirla.
        $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
        $admin->syncRoles(['super_admin']);
        $this->actingAs($admin);
        session()->forget(CurrentSite::SESSION_KEY);

        Livewire::test(ListCharges::class)
            ->mountAction('nuevoCobro')
            ->setActionData([
                'patient_id' => $patient->getKey(),
                'service_id' => $service->getKey(),
            ])
            ->callMountedAction();

        $this->assertSame(
            0,
            Charge::query()->where('payable_id', $patient->getKey())->where('payable_type', Patient::class)->count(),
        );
    }

    public function test_p0c_agregar_servicio_al_editar_la_cita_crea_su_cobro(): void
    {
        $patient = $this->pacienteConApellido('Ticona');
        $doctor = Doctor::query()->orderBy('id')->firstOrFail();
        $service = Service::factory()->create();
        ServicePrice::factory()->for($service)->price('90.00')->create(['site_id' => $this->site->id]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'site_id' => $this->site->id,
            'service_id' => null,
            'status' => AppointmentStatus::Pending,
            'starts_at' => '2026-12-22 11:00:00',
            'ends_at' => '2026-12-22 11:45:00',
        ]);

        $this->actingAs($this->recepcion);

        Livewire::test(EditAppointment::class, ['record' => $appointment->getKey()])
            ->fillForm(['service_id' => $service->getKey()])
            ->call('save')
            ->assertHasNoFormErrors();

        $charge = Charge::query()->where('appointment_id', $appointment->getKey())->first();

        $this->assertInstanceOf(Charge::class, $charge);
        $this->assertSame(9000, (int) $charge->getAttribute('amount_cents'));
    }

    public function test_p0c_el_aviso_de_cita_sin_servicio_no_culpa_al_precio(): void
    {
        $patient = $this->pacienteConApellido('Vaca');
        $doctor = Doctor::query()->orderBy('id')->firstOrFail();

        $this->actingAs($this->recepcion);

        Livewire::test(CreateAppointment::class)
            ->fillForm([
                'patient_id' => $patient->getKey(),
                'doctor_id' => $doctor->getKey(),
                'service_id' => null,
                'starts_at' => '2026-12-22 15:00:00',
                'ends_at' => '2026-12-22 15:30:00',
                'status' => AppointmentStatus::Pending->value,
                'reason' => 'Consulta sin servicio',
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified(__('caja.messages.charge_not_created'));
    }

    public function test_p0c_un_medico_sin_permiso_de_cobro_no_genera_cobro_al_firmar(): void
    {
        $patient = $this->pacienteConApellido('Huanca');
        $doctor = Doctor::query()->orderBy('id')->firstOrFail();
        $service = Service::factory()->create();
        ServicePrice::factory()->for($service)->price('65.00')->create(['site_id' => $this->site->id]);

        $consultation = MedicalConsultation::query()->create([
            'patient_id' => $patient->getKey(),
            'doctor_id' => $doctor->getKey(),
            'appointment_id' => null,
            'occurred_at' => now(),
            'status' => ConsultationStatus::Draft,
            'chief_complaint' => 'Control',
        ]);

        ConsultationDiagnosis::query()->create([
            'consultation_id' => $consultation->getKey(),
            'code_system' => 'CIE-10',
            'code' => 'Z00',
            'diagnosis_text' => 'Control médico general',
            'certainty' => 'confirmed',
            'is_primary' => true,
            'created_at' => now(),
        ]);

        $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
        $medico->syncRoles(['medico']);
        $medico->sites()->sync([$this->site->getKey()]);
        $this->actingAs($medico);
        SignatureReauthGuard::markConfirmed();
        session([CurrentSite::SESSION_KEY => (int) $this->site->getKey()]);

        Livewire::test(ViewMedicalConsultation::class, [
            'record' => $consultation->getKey(),
        ])
            ->callAction('firmarConsulta', data: [
                'service_id' => $service->getKey(),
                'care_episode_id' => null,
                'episode_title' => 'Episodio clínico ambulatorio',
            ]);

        $this->assertSame(
            0,
            Charge::query()->withoutGlobalScopes()->where('reference', 'CONSULTA-'.$consultation->getKey())->count(),
        );
    }

    public function test_p0c_firmar_una_consulta_sin_cita_ofrece_generar_cobro(): void
    {
        $patient = $this->pacienteConApellido('Nina');
        $doctor = Doctor::query()->orderBy('id')->firstOrFail();
        $service = Service::factory()->create();
        ServicePrice::factory()->for($service)->price('70.00')->create(['site_id' => $this->site->id]);

        $consultation = MedicalConsultation::query()->create([
            'patient_id' => $patient->getKey(),
            'doctor_id' => $doctor->getKey(),
            'appointment_id' => null,
            'occurred_at' => now(),
            'status' => ConsultationStatus::Draft,
            'chief_complaint' => 'Dolor de cabeza',
        ]);

        ConsultationDiagnosis::query()->create([
            'consultation_id' => $consultation->getKey(),
            'code_system' => 'CIE-10',
            'code' => 'R51',
            'diagnosis_text' => 'Cefalea tensional',
            'certainty' => 'confirmed',
            'is_primary' => true,
            'created_at' => now(),
        ]);

        $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
        $medico->syncRoles(['medico']);
        $medico->sites()->sync([$this->site->getKey()]);
        // Generar el cobro es una capacidad de caja: el rol la necesita para que
        // la acción ofrezca el servicio (F10).
        $medico->givePermissionTo('Create:Charge');
        $this->actingAs($medico);
        SignatureReauthGuard::markConfirmed();
        session([CurrentSite::SESSION_KEY => (int) $this->site->getKey()]);

        $this->assertTrue(MedicalConsultationResource::canOfferCharge($consultation));

        Livewire::test(ViewMedicalConsultation::class, [
            'record' => $consultation->getKey(),
        ])
            ->callAction('firmarConsulta', data: [
                'service_id' => $service->getKey(),
                'care_episode_id' => null,
                'episode_title' => 'Episodio clínico ambulatorio',
            ])
            ->assertHasNoActionErrors();

        // El cobro puede no ser visible para el médico por el scope de sede y
        // de citas propias; se comprueba en la base sin scopes.
        $charge = Charge::query()
            ->withoutGlobalScopes()
            ->where('reference', 'CONSULTA-'.$consultation->getKey())
            ->first();

        $this->assertInstanceOf(Charge::class, $charge);
        $this->assertSame(7000, (int) $charge->getAttribute('amount_cents'));
        $this->assertSame($patient->getKey(), (int) $charge->getAttribute('payable_id'));
    }
}
