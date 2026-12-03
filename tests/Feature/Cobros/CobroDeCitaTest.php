<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Actions\Cobros\AnularCobroDeCita;
use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Exceptions\ChargeNotPayable;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Money;

/**
 * Cobro por cita con precio congelado (#38, FIN-02).
 */
class CobroDeCitaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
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

    private function citaConServicio(string $price = '150.00'): array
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

        return [$appointment, $service, $price];
    }

    public function test_la_cita_genera_un_cobro_con_el_precio_vigente_congelado(): void
    {
        $this->enTransaccion(function (): void {
            [$appointment, $service, $price] = $this->citaConServicio('150.00');

            $charge = app(SincronizarCobroDeCita::class)->execute($appointment);

            $this->assertInstanceOf(Charge::class, $charge);
            $this->assertSame(ChargeState::Open, $charge->status);
            $this->assertTrue($charge->amount->equals(Money::ofDecimal('150.00')));
            $this->assertSame('150.00', (string) $charge->getAttribute('frozen_price'));
            $this->assertSame($appointment->id, (int) $charge->getAttribute('appointment_id'));
            $this->assertSame($service->id, (int) $charge->getAttribute('service_id'));
            $this->assertTrue($charge->payable->is($appointment->patient));
        });
    }

    public function test_el_precio_congelado_no_cambia_aunque_el_catalogo_sube(): void
    {
        $this->enTransaccion(function (): void {
            [$appointment, $service] = $this->citaConServicio('150.00');

            $first = app(SincronizarCobroDeCita::class)->execute($appointment);

            // El catálogo sube el precio cerrando la vigencia anterior.
            ServicePrice::query()->where('service_id', $service->id)->update(['valid_to' => now()->toDateString()]);

            ServicePrice::factory()->for($service)->price('300.00')->create([
                'site_id' => $appointment->site_id,
                'valid_from' => now()->addDay()->toDateString(),
            ]);

            $this->assertTrue($first->refresh()->amount->equals(Money::ofDecimal('150.00')));
            $this->assertSame('150.00', (string) $first->getAttribute('frozen_price'));
        });
    }

    public function test_recalcular_un_cobro_sin_pagos_solo_cambia_si_cambia_el_servicio(): void
    {
        $this->enTransaccion(function (): void {
            [$appointment, $service, $price] = $this->citaConServicio('150.00');

            $charge = app(SincronizarCobroDeCita::class)->execute($appointment);

            // Re-sincronizar sin cambiar el servicio NO reprecia el cobro abierto
            // (F7): el importe pactado no se toca.
            $charge->forceFill(['amount_cents' => Money::ofDecimal('999.00')->cents])->save();
            $charge->payments()->delete();

            $sincronizado = app(SincronizarCobroDeCita::class)->execute($appointment);

            $this->assertTrue($sincronizado->refresh()->amount->equals(Money::ofDecimal('999.00')));

            // Si el servicio de la cita cambia, el cobro se recalcula.
            $otro = \App\Models\Service::factory()->create(['name' => 'Otro servicio']);
            \App\Models\ServicePrice::factory()->for($otro)->price('200.00')->create(['site_id' => $appointment->getAttribute('site_id')]);

            $appointment->forceFill(['service_id' => $otro->getKey()])->save();

            $recalculado = app(SincronizarCobroDeCita::class)->execute($appointment->refresh());

            $this->assertTrue($recalculado->refresh()->amount->equals(Money::ofDecimal('200.00')));
        });
    }

    public function test_recalcular_un_cobro_con_pagos_esta_bloqueado(): void
    {
        $this->enTransaccion(function (): void {
            [$appointment] = $this->citaConServicio('150.00');

            $charge = app(SincronizarCobroDeCita::class)->execute($appointment);

            $charge->recordPayment(Money::ofDecimal('150.00'));

            $this->expectException(ChargeNotPayable::class);

            app(SincronizarCobroDeCita::class)->execute($appointment);
        });
    }

    public function test_cancelar_una_cita_con_pagos_deja_saldo_a_devolver_sin_borrar_filas(): void
    {
        $this->enTransaccion(function (): void {
            [$appointment] = $this->citaConServicio('150.00');

            $charge = app(SincronizarCobroDeCita::class)->execute($appointment);
            $charge->recordPayment(Money::ofDecimal('150.00'));

            $paymentsBefore = $charge->payments()->count();

            app(AnularCobroDeCita::class)->execute($appointment, 'Paciente no asistió');

            $charge->refresh();

            $this->assertSame(ChargeState::Voided, $charge->status);
            $this->assertSame($paymentsBefore, $charge->payments()->count());
            $this->assertSame(15000, (int) $charge->getAttribute('refund_pending_cents'));
            $this->assertNotNull($charge->getAttribute('refund_pending_at'));
        });
    }

    public function test_cancelar_una_cita_sin_pagos_anula_el_cobro_sin_devolucion(): void
    {
        $this->enTransaccion(function (): void {
            [$appointment] = $this->citaConServicio('150.00');

            $charge = app(SincronizarCobroDeCita::class)->execute($appointment);

            app(AnularCobroDeCita::class)->execute($appointment, 'Reprogramada');

            $charge->refresh();

            $this->assertSame(ChargeState::Voided, $charge->status);
            $this->assertNull($charge->getAttribute('refund_pending_cents'));
        });
    }

    public function test_una_cita_sin_servicio_no_genera_cobro_pero_sigue_siendo_valida(): void
    {
        $this->enTransaccion(function (): void {
            $appointment = Appointment::factory()->create([
                'patient_id' => Patient::query()->orderBy('id')->value('id'),
                'doctor_id' => Doctor::query()->orderBy('id')->value('id'),
                'site_id' => Site::query()->orderBy('id')->value('id'),
                'status' => AppointmentStatus::Pending,
                'service_id' => null,
            ]);

            // Sin servicio no hay cobro, pero la cita (agenda histórica) no falla.
            $this->assertNull(app(SincronizarCobroDeCita::class)->execute($appointment));
            $this->assertSame(0, Charge::query()->where('appointment_id', $appointment->id)->count());
        });
    }
}
