<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Actions\Cobros\AbrirCaja;
use App\Actions\Cobros\CerrarCaja;
use App\Actions\Cobros\RegistrarPagoManual;
use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Enums\AppointmentStatus;
use App\Filament\Exports\CashSessionExporter;
use App\Models\Appointment;
use App\Models\CashSession;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Money;

/**
 * Caja diaria por usuario y sede (#40, FIN-04).
 */
class CajaTest extends TestCase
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

    private function cajero(): User
    {
        return User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
    }

    private function sede(): Site
    {
        return Site::query()->orderBy('id')->firstOrFail();
    }

    private function cobro(string $price = '100.00'): Charge
    {
        $patient = Patient::query()->orderBy('id')->firstOrFail();
        $doctor = Doctor::query()->orderBy('id')->firstOrFail();
        $site = $this->sede();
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

    public function test_se_abre_una_caja_y_no_se_puede_abrir_otra_en_la_misma_sede(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();
            $site = $this->sede();

            $session = app(AbrirCaja::class)->execute((int) $user->id, (int) $site->id, Money::ofDecimal('100.00'));

            $this->assertTrue($session->isOpen());
            $this->assertSame(10000, $session->opening_cents);

            $this->expectException(InvalidArgumentException::class);

            app(AbrirCaja::class)->execute((int) $user->id, (int) $site->id);
        });
    }

    public function test_un_usuario_puede_tener_cajas_en_sedes_distintas(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();
            $sites = Site::query()->orderBy('id')->limit(2)->get();

            $this->assertGreaterThanOrEqual(2, $sites->count());

            app(AbrirCaja::class)->execute((int) $user->id, (int) $sites[0]->id);
            $second = app(AbrirCaja::class)->execute((int) $user->id, (int) $sites[1]->id);

            $this->assertTrue($second->isOpen());
        });
    }

    public function test_el_efectivo_se_ata_a_la_caja_y_entra_en_los_totales(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();
            $this->actingAs($user);

            $session = app(AbrirCaja::class)->execute((int) $user->id, (int) $this->sede()->id);

            app(RegistrarPagoManual::class)->execute(
                charge: $this->cobro('100.00'),
                amount: Money::ofDecimal('100.00'),
                method: PaymentMethod::Cash,
            );

            $this->assertSame(10000, $session->totalsByMethod()['cash'] ?? 0);
        });
    }

    public function test_el_cierre_calcula_la_diferencia_y_congela_totales(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();
            $this->actingAs($user);

            $session = app(AbrirCaja::class)->execute((int) $user->id, (int) $this->sede()->id, Money::ofDecimal('50.00'));

            app(RegistrarPagoManual::class)->execute(
                charge: $this->cobro('100.00'),
                amount: Money::ofDecimal('100.00'),
                method: PaymentMethod::Cash,
            );

            $closed = app(CerrarCaja::class)->execute(
                session: $session,
                counted: Money::ofDecimal('145.00'),
                notes: 'Faltaron Bs 5',
                closedBy: (int) $user->id,
            );

            $this->assertTrue($closed->isClosed());
            // Apertura 50 + efectivo 100 = 150 esperado; contado 145 => -5.
            $this->assertSame(15000, $closed->expected_cash_cents);
            $this->assertSame(-500, $closed->difference_cents);
            $this->assertSame(10000, $closed->totals_by_method['cash'] ?? 0);
            $this->assertSame('Faltaron Bs 5', $closed->closing_notes);
        });
    }

    public function test_el_cierre_con_diferencia_exige_motivo(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();
            $this->actingAs($user);

            $session = app(AbrirCaja::class)->execute((int) $user->id, (int) $this->sede()->id);

            $this->expectException(InvalidArgumentException::class);

            app(CerrarCaja::class)->execute($session, Money::ofDecimal('10.00'));
        });
    }

    public function test_una_caja_cerrada_no_se_puede_volver_a_cerrar(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();

            $session = app(AbrirCaja::class)->execute((int) $user->id, (int) $this->sede()->id);
            app(CerrarCaja::class)->execute($session, Money::ofDecimal('0.00'));

            $this->expectException(InvalidArgumentException::class);

            app(CerrarCaja::class)->execute($session->refresh(), Money::ofDecimal('0.00'));
        });
    }

    public function test_la_base_impide_dos_cajas_abiertas_del_mismo_usuario_y_sede(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();
            $site = $this->sede();

            CashSession::factory()->create([
                'user_id' => $user->id,
                'site_id' => $site->id,
                'status' => CashSession::STATUS_OPEN,
            ]);

            $threw = false;

            try {
                DB::transaction(fn () => CashSession::factory()->create([
                    'user_id' => $user->id,
                    'site_id' => $site->id,
                    'status' => CashSession::STATUS_OPEN,
                ]));
            } catch (QueryException) {
                $threw = true;
            }

            $this->assertTrue($threw, 'El índice único parcial debe impedir la segunda caja abierta.');
        });
    }

    public function test_el_exportador_de_caja_incluye_todos_los_metodos(): void
    {
        $labels = array_map(
            static fn ($column): string => (string) $column->getLabel(),
            CashSessionExporter::getColumns(),
        );

        $this->assertContains(__('caja.methods.cash'), $labels);
        $this->assertContains(__('caja.methods.transfer'), $labels);
        $this->assertContains(__('caja.methods.card'), $labels);
        $this->assertContains(__('caja.methods.voucher'), $labels);
        $this->assertContains(__('caja.fields.expected'), $labels);
        $this->assertContains(__('caja.fields.difference'), $labels);
    }

    public function test_el_cierre_sin_diferencia_no_exige_motivo(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();
            $this->actingAs($user);

            $session = app(AbrirCaja::class)->execute((int) $user->id, (int) $this->sede()->id, Money::ofDecimal('20.00'));

            $closed = app(CerrarCaja::class)->execute($session, Money::ofDecimal('20.00'));

            $this->assertSame(0, $closed->difference_cents);
            $this->assertNull($closed->closing_notes);
        });
    }
}
