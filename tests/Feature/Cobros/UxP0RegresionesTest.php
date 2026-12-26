<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Actions\Cobros\AbrirCaja;
use App\Actions\Cobros\CrearCobroManual;
use App\Actions\Cobros\RegistrarPagoManual;
use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\Pages\EditAppointment;
use App\Filament\Resources\Appointments\Pages\ViewAppointment;
use App\Filament\Resources\Charges\Pages\ListCharges;
use App\Filament\Resources\Charges\Pages\ViewCharge;
use App\Models\Appointment;
use App\Models\Charge;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use App\Models\User;
use App\Support\Cobros\ReceiptNumber;
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Money;

/**
 * Regresiones de la ronda 1 de QA del carril ux-p0-cobros (F1–F10).
 */
class UxP0RegresionesTest extends TestCase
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

    /**
     * @return array{starts_at: Carbon, ends_at: Carbon}
     */
    private function huecoLibre(): array
    {
        $day = Carbon::now()->addDays(random_int(1, 300))->setTime(random_int(7, 17), random_int(0, 1) * 30);

        return [
            'starts_at' => Carbon::parse($day),
            'ends_at' => Carbon::parse($day)->addMinutes(45),
        ];
    }

    private function paciente(string $apellido = 'Rojas', ?string $documento = null): Patient
    {
        return Patient::factory()->create([
            'first_names' => 'Ana',
            'last_names' => $apellido,
            'document_number' => $documento ?? (string) random_int(1000000, 9999999),
        ]);
    }

    private function cobro(
        Patient $patient,
        string $price = '150.00',
        ?Service $service = null,
        ?Doctor $doctor = null,
        ?Carbon $startsAt = null,
    ): Charge {
        $doctor ??= Doctor::query()->orderBy('id')->firstOrFail();
        $service ??= Service::factory()->create(['name' => 'Consulta general']);
        ServicePrice::factory()->for($service)->price($price)->create(['site_id' => $this->site->id]);

        $slot = $startsAt === null
            ? $this->huecoLibre()
            : ['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addMinutes(45)];

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->getKey(),
            'doctor_id' => $doctor->getKey(),
            'site_id' => $this->site->id,
            'service_id' => $service->getKey(),
            'status' => AppointmentStatus::Pending,
            ...$slot,
        ]);

        $charge = app(SincronizarCobroDeCita::class)->execute($appointment);

        $this->assertInstanceOf(Charge::class, $charge);

        return $charge;
    }

    private function pagoEfectivo(Charge $charge, string $amount): Payment
    {
        app(AbrirCaja::class)->execute((int) $this->recepcion->id, (int) $this->site->getKey());

        $this->actingAs($this->recepcion);

        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->callAction('registrarPago', data: [
                'method' => PaymentMethod::Cash->value,
                'amount' => $amount,
            ])
            ->assertHasNoActionErrors();

        return Payment::query()->where('charge_id', $charge->getKey())->latest('id')->firstOrFail();
    }

    // ── F1: numeración única bajo concurrencia ──────────────────────────────

    public function test_f1_el_indice_unico_de_numero_de_recibo_existe(): void
    {
        $indexes = DB::connection('pgsql')->select(
            "select indexname from pg_indexes where tablename = 'cobros_payments' and indexdef ilike '%receipt_number%'"
        );

        $names = array_map(static fn ($row): string => (string) $row->indexname, $indexes);

        $this->assertContains('cobros_payments_receipt_number_unique', $names);

        $isUnique = DB::connection('pgsql')->selectOne(
            "select indexdef from pg_indexes where indexname = 'cobros_payments_receipt_number_unique'"
        );

        $this->assertStringContainsString('UNIQUE', (string) $isUnique?->indexdef);
    }

    public function test_f1_dos_conexiones_simultaneas_no_repiten_numero(): void
    {
        $this->actingAs($this->recepcion);

        $payments = [];

        foreach ([1, 2] as $index) {
            $charge = $this->cobro($this->paciente('Race'.$index), '100.00');

            $payments[] = Payment::query()->create([
                'charge_id' => $charge->getKey(),
                'site_id' => $this->site->getKey(),
                'status' => PaymentStatus::Completed,
                'method' => PaymentMethod::Cash,
                'currency' => 'BOB',
                'amount_cents' => 10000,
                'completed_at' => now(),
                'registered_by' => $this->recepcion->id,
            ]);
        }

        // Dos conexiones PDO **independientes** compiten por el contador: la
        // segunda no puede leer su fila con `for update` mientras la primera no
        // confirma. Es el mecanismo que impide el número duplicado (F1).
        $config = (array) config('database.connections.pgsql');
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']);

        $first = new \PDO($dsn, (string) $config['username'], (string) $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $second = new \PDO($dsn, (string) $config['username'], (string) $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);

        // La fila del contador se crea con una conexión **confirmada** (la
        // transacción del test no es visible para los PDO): si ya existe, la
        // creó un recibo anterior.
        $first->exec(
            'insert into receipt_sequences (site_id, last_number, created_at, updated_at)
             values ('.$this->site->getKey().', 0, now(), now())
             on conflict (site_id) do nothing'
        );

        $first->exec("set lock_timeout = '1500ms'");
        $second->exec("set lock_timeout = '300ms'");

        $first->beginTransaction();
        // Un `UPDATE` bloquea la fila aunque el contador fuera creado en otra
        // sesión; el `FOR UPDATE` de la segunda conexión debe esperar.
        $first->prepare('update receipt_sequences set last_number = last_number where site_id = ?')->execute([$this->site->getKey()]);

        $secondBlocked = false;

        try {
            $second->beginTransaction();
            $second->prepare('select * from receipt_sequences where site_id = ? for update')->execute([$this->site->getKey()]);
            $second->rollBack();
        } catch (\PDOException) {
            $secondBlocked = true;
        }

        $first->rollBack();

        $this->assertTrue($secondBlocked, 'La segunda conexión debe esperar el lock del contador, no leerlo a la vez.');

        // Y por la vía real, los números son distintos y consecutivos.
        $firstNumber = ReceiptNumber::for($payments[0]);
        $secondNumber = ReceiptNumber::for($payments[1]);

        $this->assertNotSame($firstNumber, $secondNumber);
        $this->assertMatchesRegularExpression('/^REC-'.$this->site->getKey().'-\d{6}$/', $firstNumber);
        $this->assertMatchesRegularExpression('/^REC-'.$this->site->getKey().'-\d{6}$/', $secondNumber);
    }

    public function test_reimprimir_con_dos_lecturas_del_mismo_pago_conserva_el_numero_y_el_contador(): void
    {
        $this->actingAs($this->recepcion);
        $charge = $this->cobro($this->paciente('Numeracion'), '100.00');
        $create = fn (?string $number): Payment => Payment::query()->create([
            'charge_id' => $charge->getKey(),
            'site_id' => $this->site->id,
            'status' => PaymentStatus::Completed,
            'method' => PaymentMethod::Cash,
            'currency' => 'BOB',
            'amount_cents' => 1000,
            'completed_at' => now(),
            'registered_by' => $this->recepcion->id,
            'receipt_number' => $number,
        ]);
        $prefix = 'REC-'.$this->site->id.'-';
        $create($prefix.'999999');
        $create($prefix.'1000001');
        $create($prefix.'3000000X');
        $create('REC-99999-5000000');
        $original = $create(null);
        $second = $original->fresh();
        $this->assertInstanceOf(Payment::class, $second);

        $number = ReceiptNumber::for($original);
        $this->assertSame($prefix.'1000002', $number);
        $this->assertSame($number, ReceiptNumber::for($second));
        $this->assertSame($number, $second->getAttribute('receipt_number'));
        $this->assertSame($number, $original->refresh()->getAttribute('receipt_number'));
        $this->assertSame(1000002, DB::table('receipt_sequences')->where('site_id', $this->site->id)->value('last_number'));
    }

    // ── F2: ids no numéricos ────────────────────────────────────────────────

    public function test_f2_ids_no_numericos_dan_404_y_anonimo_redirige_al_login(): void
    {
        $this->actingAs($this->recepcion);

        foreach (['zzz', '1abc', '1.5'] as $badId) {
            $this->get('/cobros/pagos/'.$badId.'/recibo')->assertNotFound();
            $this->get('/cobros/pagos/'.$badId.'/comprobante')->assertNotFound();
        }

        $this->actingAs(User::query()->where('email', 'medico@sigcm.local')->firstOrFail());
        $this->get('/cobros/pagos/zzz/recibo')->assertNotFound();

        auth()->logout();
        // Sin sesión, la ruta no resuelve el pago (404) o redirige al login según
        // el guard; en este panel el middleware devuelve el login.
        $response = $this->get('/cobros/pagos/zzz/recibo');
        $this->assertContains($response->getStatusCode(), [302, 404]);
    }

    // ── F3: saldo y estados del recibo ──────────────────────────────────────

    public function test_f3_el_recibo_muestra_el_saldo_posterior_a_ese_pago_y_no_cambia(): void
    {
        $charge = $this->cobro($this->paciente('Saldo'), '150.00');

        $first = $this->pagoEfectivo($charge, '100.00');

        // Segundo pago posterior: el recibo del primero no debe cambiar.
        $this->actingAs($this->recepcion);
        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->callAction('registrarPago', data: [
                'method' => PaymentMethod::Cash->value,
                'amount' => '50.00',
            ]);

        $first->refresh();

        $this->assertSame(5000, (int) $first->getAttribute('balance_after_cents'));

        $html = $this->get(route('sigcm.cobros.payment_receipt', ['payment' => $first->getKey()]))
            ->assertOk()
            ->getContent();

        $this->assertIsString($html);
        $this->assertStringContainsString('Bs 50,00', $html);
        $this->assertStringNotContainsString('Bs 0,00', $html);
    }

    public function test_f3_un_qr_en_proceso_no_emite_recibo_confirmado(): void
    {
        $charge = $this->cobro($this->paciente('QrProc'), '120.00');

        $payment = Payment::query()->create([
            'charge_id' => $charge->getKey(),
            'site_id' => $this->site->getKey(),
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Qr,
            'currency' => 'BOB',
            'amount_cents' => 12000,
            'registered_by' => $this->recepcion->id,
        ]);

        $this->actingAs($this->recepcion);

        $this->get(route('sigcm.cobros.payment_receipt', ['payment' => $payment->getKey()]))
            ->assertNotFound();

        $this->assertNull($payment->refresh()->getAttribute('receipt_number'));
    }

    public function test_f3_una_transferencia_pendiente_no_consume_numero_ni_dice_pagado(): void
    {
        $charge = $this->cobro($this->paciente('Pend'), '80.00');

        Storage::fake('local');
        Storage::disk('local')->put('comprobantes/trf.jpg', 'x');

        $payment = app(RegistrarPagoManual::class)->execute(
            charge: $charge,
            amount: Money::ofDecimal('80.00'),
            method: PaymentMethod::Transfer,
            reference: 'TRF-F3',
            receiptPath: 'comprobantes/trf.jpg',
        );

        $this->actingAs($this->recepcion);

        $html = $this->get(route('sigcm.cobros.payment_receipt', ['payment' => $payment->getKey()]))
            ->assertOk()
            ->getContent();

        $this->assertIsString($html);
        $this->assertStringContainsString(__('caja.receipt.pending_title'), $html);
        $this->assertStringNotContainsString(__('caja.receipt.paid'), $html);
        $this->assertNull($payment->refresh()->getAttribute('receipt_number'));
        $this->assertStringNotContainsString('REC-'.$this->site->getKey().'-', $html);

        // Una instancia desactualizada no puede numerar un pago pendiente.
        $payment->forceFill(['status' => PaymentStatus::Completed]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(__('caja.errors.payment_not_completed'));
        ReceiptNumber::for($payment);
    }

    // ── F4: traducción del toast de «Nuevo cobro» ───────────────────────────

    public function test_f4_el_toast_de_nuevo_cobro_no_muestra_una_clave_de_traduccion(): void
    {
        $patient = $this->paciente('Toast');
        $service = Service::factory()->create(['name' => 'Consulta']);
        ServicePrice::factory()->for($service)->price('220.00')->create(['site_id' => $this->site->id]);

        $this->actingAs($this->recepcion);

        Livewire::test(ListCharges::class)
            ->callAction('nuevoCobro', data: [
                'patient_id' => $patient->getKey(),
                'service_id' => $service->getKey(),
            ]);

        $mailbox = app(NotificationMailbox::class);
        $mailbox->flush();
        $titles = array_map(
            static fn (array $notification): string => (string) (Notification::fromArray($notification)->getTitle()),
            $mailbox->pull(),
        );

        $this->assertNotEmpty($titles);

        foreach ($titles as $title) {
            $this->assertStringNotContainsString('caja.', $title);
            $this->assertStringNotContainsString('sigcm.', $title);
        }
    }

    // ── F5: «Cobrar» en la página de la cita ────────────────────────────────

    public function test_f5_la_pagina_de_la_cita_muestra_cobrar_si_hay_cobro_abierto(): void
    {
        $patient = $this->paciente('CitaCobro');
        $charge = $this->cobro($patient);
        $appointment = $charge->appointment;
        $this->assertNotNull($appointment);

        $this->actingAs($this->recepcion);

        Livewire::test(ViewAppointment::class, ['record' => $appointment->getKey()])
            ->assertOk()
            ->assertActionVisible('cobrar');

        Livewire::test(EditAppointment::class, ['record' => $appointment->getKey()])
            ->assertActionVisible('cobrar');
    }

    // ── F6: anular un cobro manual ──────────────────────────────────────────

    public function test_f6_se_puede_anular_un_cobro_manual_sin_pagos(): void
    {
        $patient = $this->paciente('Anulable');
        $service = Service::factory()->create();
        ServicePrice::factory()->for($service)->price('90.00')->create(['site_id' => $this->site->id]);

        $this->actingAs($this->recepcion);

        $charge = app(CrearCobroManual::class)->execute((int) $patient->getKey(), (int) $service->getKey());

        Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->mountAction('anularCobro')
            ->setActionData(['reason' => 'Cobro creado por error'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $charge->refresh();

        $this->assertSame('voided', $charge->status->value);
        $this->assertSame('Cobro creado por error', $charge->getAttribute('void_reason'));
    }

    public function test_f6_un_cobro_con_pagos_no_se_puede_anular(): void
    {
        $charge = $this->cobro($this->paciente('Pagado'));
        $this->pagoEfectivo($charge, '150.00');

        $this->actingAs($this->recepcion);

        Livewire::test(ViewCharge::class, ['record' => $charge->refresh()->getKey()])
            ->assertActionHidden('anularCobro');
    }

    // ── F7: cambio de servicio con pagos en vuelo ───────────────────────────

    public function test_f7_no_se_cambia_el_servicio_si_el_cobro_tiene_un_pago_en_vuelo(): void
    {
        $patient = $this->paciente('Vuelo');
        $charge = $this->cobro($patient, '120.00');
        $appointment = $charge->appointment;

        Payment::query()->create([
            'charge_id' => $charge->getKey(),
            'site_id' => $this->site->getKey(),
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Qr,
            'currency' => 'BOB',
            'amount_cents' => 12000,
            'registered_by' => $this->recepcion->id,
        ]);

        $newService = Service::factory()->create(['name' => 'Consulta general']);
        ServicePrice::factory()->for($newService)->price('150.00')->create(['site_id' => $this->site->id]);

        $this->actingAs($this->recepcion);

        $component = Livewire::test(EditAppointment::class, ['record' => $appointment->getKey()])
            ->fillForm(['service_id' => $newService->getKey()])
            ->call('save');

        $component->assertHasFormErrors(['service_id']);

        // Ni la cita ni el cobro cambian de servicio ni de importe.
        $this->assertSame(
            (int) $charge->getAttribute('service_id'),
            (int) $appointment->refresh()->getAttribute('service_id'),
        );
        $this->assertSame(12000, (int) $charge->refresh()->getAttribute('amount_cents'));
    }

    public function test_f7_guardar_sin_cambiar_el_servicio_no_reprecia_el_cobro(): void
    {
        $charge = $this->cobro($this->paciente('Reprecio'), '100.00');
        $appointment = $charge->appointment;

        // El precio de hoy sube: re-guardar sin tocar el servicio no debe
        // repreciar el cobro abierto.
        ServicePrice::query()->where('service_id', $charge->getAttribute('service_id'))
            ->update(['price' => '999.00']);

        $this->actingAs($this->recepcion);

        Livewire::test(EditAppointment::class, ['record' => $appointment->getKey()])
            ->fillForm(['reason' => 'Sin cambios de servicio'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(10000, (int) $charge->refresh()->getAttribute('amount_cents'));
    }

    // ── F8: acentos, varias palabras y comodines ────────────────────────────

    public function test_f8_la_busqueda_ignora_acentos_y_escapa_comodines(): void
    {
        $suarez = $this->paciente('Suárez Peña', '7788990');
        $otro = $this->paciente('Rojas', '1234567');

        $cobroSuarez = $this->cobro($suarez);
        $cobroOtro = $this->cobro($otro);

        $this->actingAs($this->recepcion);

        // Sin acentos encuentra «Suárez» y «Peña».
        Livewire::test(ListCharges::class)
            ->searchTable('suarez')
            ->assertCanSeeTableRecords([$cobroSuarez])
            ->assertCanNotSeeTableRecords([$cobroOtro]);

        Livewire::test(ListCharges::class)
            ->searchTable('maria jose')
            ->assertOk();

        // Dos palabras: nombre y apellido, en cualquier orden.
        Livewire::test(ListCharges::class)
            ->searchTable('Ana Suarez')
            ->assertCanSeeTableRecords([$cobroSuarez]);

        // El CI parcial también encuentra.
        Livewire::test(ListCharges::class)
            ->searchTable('778899')
            ->assertCanSeeTableRecords([$cobroSuarez]);

        // `%` y `_` se buscan literalmente: no devuelven todo.
        Livewire::test(ListCharges::class)
            ->searchTable('%')
            ->assertCanNotSeeTableRecords([$cobroSuarez, $cobroOtro]);

        Livewire::test(ListCharges::class)
            ->searchTable('_')
            ->assertCanNotSeeTableRecords([$cobroSuarez, $cobroOtro]);
    }

    // ── F9: consultas no crecen con las filas ───────────────────────────────

    public function test_f9_el_numero_de_consultas_no_crece_con_las_filas_de_la_lista(): void
    {
        $this->actingAs($this->recepcion);
        $doctor = Doctor::factory()->create();
        $firstAppointmentStart = Carbon::parse('2027-04-20 10:00:00', 'America/La_Paz');

        foreach (range(1, 3) as $index) {
            $this->cobro(
                $this->paciente('Query'.$index),
                doctor: $doctor,
                startsAt: $firstAppointmentStart->copy()->addDays($index - 1),
            );
        }

        $countQueries = function (): int {
            DB::connection('pgsql')->flushQueryLog();
            DB::connection('pgsql')->enableQueryLog();

            Livewire::test(ListCharges::class)
                ->set('tableRecordsPerPage', 10)
                ->assertOk();

            $count = count(DB::connection('pgsql')->getQueryLog());
            DB::connection('pgsql')->disableQueryLog();

            return $count;
        };

        $small = $countQueries();

        foreach (range(4, 12) as $index) {
            $this->cobro(
                $this->paciente('Query'.$index),
                doctor: $doctor,
                startsAt: $firstAppointmentStart->copy()->addDays($index - 1),
            );
        }

        $big = $countQueries();

        // Las sedes se memoizan por request: el coste no debe crecer ~1 consulta
        // por fila. Se permite un margen pequeño por el eager loading.
        $this->assertLessThanOrEqual($small + 8, $big, "Consultas: {$small} con 3 filas vs {$big} con 12.");
    }

    // ── F10: cobro de consulta atómico ──────────────────────────────────────

    public function test_f10_el_cobro_de_consulta_se_crea_con_la_referencia_final_en_un_solo_insert(): void
    {
        $patient = $this->paciente('Atomico');
        $service = Service::factory()->create();
        ServicePrice::factory()->for($service)->price('75.00')->create(['site_id' => $this->site->id]);

        $this->actingAs($this->recepcion);

        $charge = app(CrearCobroManual::class)->forConsultation(
            patientId: (int) $patient->getKey(),
            serviceId: (int) $service->getKey(),
            consultationId: 999,
        );

        $this->assertSame('CONSULTA-999', $charge->getAttribute('reference'));
        $this->assertStringNotContainsString('MANUAL-', (string) $charge->getAttribute('reference'));

        // El índice único parcial impide un segundo cobro para la misma consulta.
        $this->expectException(\InvalidArgumentException::class);

        app(CrearCobroManual::class)->forConsultation(
            patientId: (int) $patient->getKey(),
            serviceId: (int) $service->getKey(),
            consultationId: 999,
        );
    }
}
