<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Models\Patient;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Money;
use Walter\Cobros\Support\FakeGateway;

/**
 * Cableado mínimo del paquete de cobros dentro de SIGCM.
 *
 * No prueba el flujo QR completo (vive en el paquete): verifica que `Patient`
 * es `Billable`, que las tablas existen y que el tenant sale de `CurrentSite`.
 */
final class CobrosWiringTest extends TestCase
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

    public function test_las_tablas_de_cobros_existen_en_sigcm(): void
    {
        foreach (['cobros_charges', 'cobros_payments', 'cobros_credentials'] as $table) {
            $this->assertTrue(
                DB::connection('pgsql')->getSchemaBuilder()->hasTable($table),
                "Falta la tabla {$table}.",
            );
        }
    }

    public function test_patient_es_billable_y_registra_un_cobro(): void
    {
        $this->enTransaccion(function (): void {
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $charge = $patient->charge(
                amount: Money::ofDecimal('150.00'),
                concept: 'Consulta médica',
                reference: 'CITA-1',
            );

            $this->assertInstanceOf(Charge::class, $charge);
            $this->assertSame(ChargeState::Open, $charge->status);
            $this->assertTrue($charge->amount->equals(Money::ofDecimal('150.00')));
            $this->assertCount(1, $patient->charges()->get());
            $this->assertTrue($charge->payable->is($patient));
        });
    }

    public function test_un_cobro_se_paga_en_efectivo_y_se_cierra(): void
    {
        $this->enTransaccion(function (): void {
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $charge = $patient->charge(Money::ofDecimal('80.00'), 'Consulta');
            $payment = $charge->recordPayment(Money::ofDecimal('80.00'));

            // `recordPayment()` del core crea su propio modelo de pago; se
            // comprueba el estado en la base como string.
            $this->assertSame('completed', (string) DB::table('cobros_payments')->where('id', $payment->getKey())->value('status'));
            $this->assertSame(ChargeState::Paid, $charge->refresh()->status);
        });
    }

    public function test_el_driver_fake_esta_registrado_en_sigcm(): void
    {
        $this->enTransaccion(function (): void {
            $this->assertInstanceOf(FakeGateway::class, app('cobros')->driver());
        });
    }

    public function test_el_comando_doctor_valida_el_esquema_y_avisa_si_faltan_credenciales(): void
    {
        $this->artisan('cobros:doctor')
            ->expectsOutputToContain('Esquema de tablas completo')
            ->expectsOutputToContain('Faltan credenciales')
            ->assertFailed();
    }
}
