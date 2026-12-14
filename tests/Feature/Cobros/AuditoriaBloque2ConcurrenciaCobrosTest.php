<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Actions\Cobros\AnularCobro;
use App\Actions\Cobros\AnularCobroDeCita;
use App\Actions\Cobros\RegistrarPagoManual;
use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\CashSession;
use App\Models\Charge;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use App\Models\User;
use App\Support\Cobros\ReceiptNumber;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Walter\Cobros\Data\ChargeStatusResult;
use Walter\Cobros\Data\RemoteStatus;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\ChargeStatus;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Facades\Cobros;
use Walter\Cobros\Filament\Actions\CobrarConQrAction;
use Walter\Cobros\Filament\CobrosPlugin;
use Walter\Cobros\Models\Credential;
use Walter\Cobros\Models\WebhookCall;
use Walter\Cobros\Money;
use Walter\Cobros\Support\ChargeFlow;
use Walter\Cobros\Support\CredentialStore;
use Walter\Cobros\Support\FakeGateway;

/**
 * Regresiones del Bloque 2 de la auditoría integral (#111):
 * concurrencia financiera, aislamiento de credenciales, recibos y webhooks.
 */
class AuditoriaBloque2ConcurrenciaCobrosTest extends TestCase
{
    private Site $central;

    private Site $norte;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->central = Site::query()->orderBy('id')->firstOrFail();
        $this->norte = Site::query()->whereKeyNot($this->central->id)->firstOrFail();

        DB::connection('pgsql')->beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::connection('pgsql')->rollBack();
        DB::purge('pgsql');

        parent::tearDown();
    }

    private function crearCobroEn(Site $site, string $amount = '150.00'): Charge
    {
        $patient = Patient::factory()->create();
        $doctor = Doctor::factory()->create();
        $service = Service::factory()->create();
        ServicePrice::factory()->for($service)->price($amount)->create(['site_id' => $site->id]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'site_id' => $site->id,
            'service_id' => $service->id,
            'status' => AppointmentStatus::Pending,
        ]);

        /** @var Charge $charge */
        $charge = app(SincronizarCobroDeCita::class)->execute($appointment);

        return $charge;
    }

    public function test_credential_store_no_filtra_credenciales_de_otra_sede_cuando_tenant_es_nulo(): void
    {
        $credential = new Credential([
            'driver' => 'baneco',
            'environment' => 'production',
            'is_active' => true,
            'payload' => ['username' => 'user-central', 'password' => 'secreto-central'],
            'public_config' => ['base_url' => 'https://central.example.test'],
        ]);
        $credential->setAttribute('site_id', $this->central->id);
        $credential->save();

        $store = app(CredentialStore::class);

        $scoped = $store->contextFor('baneco', (int) $this->central->id, 'production');
        $this->assertSame('user-central', $scoped->credentials['username'] ?? null);

        $nullTenant = $store->contextFor('baneco', null, 'production');
        $this->assertSame([], $nullTenant->credentials);
        $this->assertSame([], $nullTenant->options);
    }

    public function test_settle_es_idempotente_y_preserva_numeracion_oficial_de_recibos(): void
    {
        $charge = $this->crearCobroEn($this->central, '150.00');
        $payment = $charge->payWithQr('fake');

        $result = new ChargeStatusResult(
            status: new RemoteStatus(
                rawCode: 'PAID',
                status: ChargeStatus::Paid,
            ),
            paidAmount: Money::ofDecimal('150.00'),
            paidAt: now(),
            receiptNumber: 'BANK-999888',
        );

        $flow = app(ChargeFlow::class);
        $flow->settle($payment, $result);
        // Un segundo settle concurrente / duplicado no debe sumar dos veces el pago.
        $flow->settle($payment->refresh(), $result);

        $charge->refresh();
        $payment->refresh();

        $this->assertSame(ChargeState::Paid, $charge->status);
        $this->assertSame(15000, (int) $charge->getAttribute('paid_amount_cents'));
        $this->assertSame(PaymentStatus::Completed, $payment->status);
        $this->assertSame('BANK-999888', $payment->metadata['bank_receipt_number'] ?? null);
        $this->assertStringStartsWith('REC-'.$this->central->id.'-', (string) $payment->getAttribute('receipt_number'));
        $this->assertSame(0, (int) $payment->getAttribute('balance_after_cents'));
    }

    public function test_receipt_number_rechaza_pagos_sin_sede_y_no_genera_rec_cero(): void
    {
        $charge = Charge::query()->create([
            'status' => ChargeState::Open,
            'amount_cents' => 10000,
            'currency' => 'BOB',
            'concept' => 'Cobro sin sede',
            'site_id' => null,
        ]);

        $payment = $charge->recordPayment(Money::ofDecimal('100.00'));

        $this->assertNull($payment->refresh()->getAttribute('receipt_number'));

        $this->expectException(InvalidArgumentException::class);
        ReceiptNumber::for($payment);
    }

    public function test_cobrar_con_qr_action_reutiliza_el_qr_abierto_sin_crear_otro(): void
    {
        /** @var FakeGateway $gateway */
        $gateway = Cobros::driver('fake');
        $charge = $this->crearCobroEn($this->central, '120.00');

        Credential::query()->where('driver', 'fake')->delete();
        $cred = new Credential([
            'driver' => 'fake',
            'environment' => 'production',
            'is_active' => true,
            'payload' => ['token' => 'ok'],
        ]);
        $cred->setAttribute('site_id', $this->central->id);
        $cred->save();

        config(['cobros.default' => 'fake']);

        $action = CobrarConQrAction::make();
        $first = $action->startOrFail($charge);
        $second = $action->startOrFail($charge->refresh());

        $this->assertSame((int) $first->getKey(), (int) $second->getKey());
        $this->assertSame(1, $charge->payments()->where('method', PaymentMethod::Qr->value)->count());
        $gateway->assertQrCreatedTimes(1);
    }

    public function test_registrar_pago_en_efectivo_rechaza_caja_cerrada_bajo_lock(): void
    {
        $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $recepcion->syncRoles(['recepcion']);
        $recepcion->sites()->sync([$this->central->id]);
        $this->actingAs($recepcion);

        $session = CashSession::factory()->closed()->create([
            'user_id' => $recepcion->id,
            'site_id' => $this->central->id,
        ]);

        $charge = $this->crearCobroEn($this->central, '90.00');

        $this->expectException(InvalidArgumentException::class);

        app(RegistrarPagoManual::class)->execute(
            charge: $charge,
            amount: Money::ofDecimal('90.00'),
            method: PaymentMethod::Cash,
            cashSession: $session,
        );
    }

    public function test_anular_cobro_y_anular_cobro_de_cita_funcionan_bajo_transaccion_y_lock(): void
    {
        $manual = Charge::query()->create([
            'site_id' => $this->central->id,
            'status' => ChargeState::Open,
            'amount_cents' => 5000,
            'currency' => 'BOB',
            'concept' => 'Curación manual',
        ]);

        $voidedManual = app(AnularCobro::class)->execute($manual, 'Error de registro');
        $this->assertSame(ChargeState::Voided, $voidedManual->status);

        $fromAppointment = $this->crearCobroEn($this->central, '100.00');
        /** @var Appointment $appointment */
        $appointment = Appointment::query()->withoutGlobalScopes()->findOrFail((int) $fromAppointment->getAttribute('appointment_id'));

        $voidedAppointment = app(AnularCobroDeCita::class)->execute($appointment, 'Paciente canceló');
        $this->assertNotNull($voidedAppointment);
        $this->assertSame(ChargeState::Voided, $voidedAppointment->status);
    }

    public function test_webhooks_aplican_deduplicacion_y_throttle_por_configuracion(): void
    {
        config([
            'cobros.webhooks.tolerance_seconds' => 300,
            'cobros.webhooks.throttle' => [
                'max_attempts' => 2,
                'decay_seconds' => 60,
            ],
        ]);

        RateLimiter::clear('cobros:webhook:fake:'.$this->central->id.':127.0.0.1');

        $payload = ['external_id' => 'QR-DEDUP-1', 'status' => 'PENDING'];

        $this->postJson('/cobros/webhooks/fake/'.$this->central->id, $payload)
            ->assertStatus(202)
            ->assertJson(['status' => 'accepted']);

        $this->postJson('/cobros/webhooks/fake/'.$this->central->id, $payload)
            ->assertStatus(202)
            ->assertJson(['status' => 'duplicate']);

        $this->assertSame(
            1,
            WebhookCall::query()->withoutGlobalScopes()->where('external_id', 'QR-DEDUP-1')->count(),
        );

        // El tercer intento en la misma ventana dispara el throttle HTTP 429.
        $this->postJson('/cobros/webhooks/fake/'.$this->central->id, $payload)
            ->assertStatus(429)
            ->assertJson(['status' => 'rate_limited']);
    }

    public function test_cobros_plugin_no_se_registra_duplicado_y_conserva_charges_index_url(): void
    {
        $panel = Filament::getPanel('admin');
        $plugin = $panel->getPlugin('filament-cobros');

        $this->assertInstanceOf(CobrosPlugin::class, $plugin);
        $this->assertNotNull($plugin->getChargesIndexUrl());
        $this->assertFalse(method_exists(CobrosPlugin::class, 'credentialsResource'));
    }
}
