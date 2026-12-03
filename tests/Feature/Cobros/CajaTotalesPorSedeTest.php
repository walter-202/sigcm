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
use App\Support\Sites\CurrentSite;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Money;
use Walter\Cobros\Support\ChargeFlow;

/**
 * El dinero de una caja no depende de quién la mira (QA ronda 4).
 *
 * Un `super_admin` con otra sede elegida en el selector veía cero pagos y
 * cerraba con totales corruptos.
 */
class CajaTotalesPorSedeTest extends TestCase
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

    /**
     * @return array{central: Site, norte: Site}
     */
    private function sedes(): array
    {
        $central = Site::query()->orderBy('id')->firstOrFail();
        $norte = Site::query()->whereKeyNot($central->id)->firstOrFail();

        return ['central' => $central, 'norte' => $norte];
    }

    private function admin(): User
    {
        /** @var User $user */
        $user = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
        $user->syncRoles(['super_admin']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    /**
     * Caja de Norte con 2000 centavos cobrados en efectivo.
     */
    private function cajaNorteConCobro(User $cajero, Site $norte): CashSession
    {
        $session = app(AbrirCaja::class)->execute(
            (int) $cajero->id,
            (int) $norte->id,
            Money::ofDecimal('50.00'),
        );

        $service = Service::factory()->create();
        ServicePrice::factory()->for($service)->price('20.00')->create(['site_id' => $norte->id]);

        $appointment = Appointment::factory()->create([
            'patient_id' => Patient::query()->orderBy('id')->value('id'),
            'doctor_id' => Doctor::query()->orderBy('id')->value('id'),
            'site_id' => $norte->id,
            'service_id' => $service->id,
            'status' => AppointmentStatus::Pending,
        ]);

        $charge = app(SincronizarCobroDeCita::class)->execute($appointment);

        $this->actingAs($cajero);
        $payment = app(RegistrarPagoManual::class)->execute(
            charge: $charge,
            amount: Money::ofDecimal('20.00'),
            method: PaymentMethod::Cash,
        );
        auth()->logout();

        return $session;
    }

    public function test_los_totales_de_una_caja_no_dependen_de_la_sede_elegida(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->admin();
            $cajero = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $cajero->sites()->sync([$sedes['norte']->id]);

            $session = $this->cajaNorteConCobro($cajero->refresh(), $sedes['norte']);

            $this->actingAs($admin);

            // Sin sede («Todas»), con Central y con Norte: el mismo resultado.
            foreach ([null, $sedes['central']->id, $sedes['norte']->id] as $chosen) {
                app(CurrentSite::class)->set($chosen);

                $fresh = CashSession::query()->withoutGlobalScopes()->findOrFail($session->id);

                $this->assertSame(
                    2000,
                    $fresh->totalsByMethod()['cash'] ?? 0,
                    'Los totales cambian según la sede elegida.',
                );
                $this->assertSame(7000, $fresh->expectedCashCents());
            }

            app(CurrentSite::class)->set(null);
        });
    }

    public function test_cerrar_una_caja_de_norte_con_central_elegida_guarda_los_totales_reales(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->admin();
            $cajero = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $cajero->sites()->sync([$sedes['norte']->id]);

            $session = $this->cajaNorteConCobro($cajero->refresh(), $sedes['norte']);

            $this->actingAs($admin);
            app(CurrentSite::class)->set($sedes['central']->id);

            $closed = app(CerrarCaja::class)->execute(
                session: $session,
                counted: Money::ofDecimal('70.00'),
                closedBy: (int) $admin->id,
            );

            // Apertura 5000 + efectivo 2000 = 7000; contado 7000 => 0.
            $this->assertSame(7000, $closed->expected_cash_cents);
            $this->assertSame(0, $closed->difference_cents);
            $this->assertSame(2000, $closed->totals_by_method['cash'] ?? 0);

            app(CurrentSite::class)->set(null);
        });
    }

    public function test_el_exportador_de_caja_muestra_el_efectivo_real_con_cualquier_sede_elegida(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->admin();
            $cajero = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $cajero->sites()->sync([$sedes['norte']->id]);

            $session = $this->cajaNorteConCobro($cajero->refresh(), $sedes['norte']);

            $this->actingAs($admin);

            foreach ([null, $sedes['central']->id, $sedes['norte']->id] as $chosen) {
                app(CurrentSite::class)->set($chosen);

                // Fila real del CSV: la columna de efectivo no puede caer a 0
                // solo porque el observador tenga otra sede elegida.
                $row = CashSessionExporter::test()->export(
                    CashSession::query()->withoutGlobalScopes()->findOrFail($session->id),
                );

                $headers = array_map(
                    static fn ($column): string => (string) $column->getLabel(),
                    CashSessionExporter::getColumns(),
                );

                $cashIndex = array_search(__('caja.fields.cash_total'), $headers, true);
                $expectedIndex = array_search(__('caja.fields.expected'), $headers, true);

                $this->assertIsInt($cashIndex);
                $this->assertIsInt($expectedIndex);

                $this->assertStringContainsString(
                    '20,00',
                    (string) $row[$cashIndex],
                    'La columna de efectivo del export cambia según la sede elegida.',
                );

                // Abierta aún no tiene esperado congelado.
                $this->assertSame('-', (string) $row[$expectedIndex]);
            }

            // Cerrada, el export también trae el esperado real (5000 + 2000).
            app(CurrentSite::class)->set($sedes['central']->id);
            app(CerrarCaja::class)->execute($session, Money::ofDecimal('70.00'), closedBy: (int) $admin->id);

            foreach ([null, $sedes['central']->id, $sedes['norte']->id] as $chosen) {
                app(CurrentSite::class)->set($chosen);

                $row = CashSessionExporter::test()->export(
                    CashSession::query()->withoutGlobalScopes()->findOrFail($session->id),
                );

                $headers = array_map(
                    static fn ($column): string => (string) $column->getLabel(),
                    CashSessionExporter::getColumns(),
                );

                $cashIndex = array_search(__('caja.fields.cash_total'), $headers, true);
                $expectedIndex = array_search(__('caja.fields.expected'), $headers, true);

                $this->assertIsInt($cashIndex);
                $this->assertIsInt($expectedIndex);

                $this->assertStringContainsString('20,00', (string) $row[$cashIndex]);
                $this->assertStringContainsString('70,00', (string) $row[$expectedIndex]);
            }

            app(CurrentSite::class)->set(null);
        });
    }

    public function test_un_flujo_de_dominio_procesa_un_pago_de_otra_sede_aunque_haya_un_usuario_autenticado(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $central = $this->usuarioDe('recepcion@sigcm.local', 'recepcion', $sedes['central']);

            // Pago QR de Norte, pendiente de consultar.
            $service = Service::factory()->create();
            ServicePrice::factory()->for($service)->price('30.00')->create(['site_id' => $sedes['norte']->id]);

            $appointment = Appointment::factory()->create([
                'patient_id' => Patient::query()->orderBy('id')->value('id'),
                'doctor_id' => Doctor::query()->orderBy('id')->value('id'),
                'site_id' => $sedes['norte']->id,
                'service_id' => $service->id,
                'status' => AppointmentStatus::Pending,
            ]);

            $charge = app(SincronizarCobroDeCita::class)->execute($appointment);
            $payment = $charge->payWithQr();

            // Autenticado como recepción de Central: el flujo de dominio debe
            // completar igual que en consola.
            $this->actingAs($central);

            app(ChargeFlow::class)->poll($payment->refresh());

            $this->assertSame(
                PaymentStatus::Completed,
                $payment->refresh()->status,
                'El pago de otra sede no debe quedarse en processing por el scope.',
            );

            // El cobro de 30.00 quedó saldado por el QR de 30.00.
            $this->assertSame(3000, (int) $charge->refresh()->getAttribute('paid_amount_cents'));
        });
    }

    private function usuarioDe(string $email, string $role, Site $site): User
    {
        /** @var User $user */
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->syncRoles([$role]);
        $user->sites()->sync([$site->id]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }
}
