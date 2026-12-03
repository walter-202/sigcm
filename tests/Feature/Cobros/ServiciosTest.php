<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Walter\Cobros\Money;

/**
 * Catálogo de servicios (#37, FIN-01).
 */
class ServiciosTest extends TestCase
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

    public function test_un_servicio_expone_duracion_y_precio_formateado(): void
    {
        $this->enTransaccion(function (): void {
            $service = Service::factory()->de45Minutos()->create();

            ServicePrice::factory()->for($service)->price('150.00')->create();

            $price = $service->priceFor(null);

            $this->assertInstanceOf(ServicePrice::class, $price);
            $this->assertSame('Bs 150,00', $price->formatted());
            $this->assertTrue($price->toMoney()->equals(Money::ofDecimal('150.00')));
            $this->assertSame(45, $service->effectiveDuration());
        });
    }

    public function test_el_precio_de_la_sede_gana_al_precio_base(): void
    {
        $this->enTransaccion(function (): void {
            $service = Service::factory()->create();
            $site = Site::query()->orderBy('id')->firstOrFail();

            ServicePrice::factory()->for($service)->price('100.00')->create(['site_id' => null]);
            ServicePrice::factory()->for($service)->price('180.00')->create(['site_id' => $site->id]);

            $this->assertSame('Bs 180,00', $service->priceFor($site->id)?->formatted());
            $this->assertSame('Bs 100,00', $service->priceFor(null)?->formatted());
        });
    }

    public function test_un_precio_vencido_no_aplica(): void
    {
        $this->enTransaccion(function (): void {
            $service = Service::factory()->create();

            ServicePrice::factory()->for($service)->price('90.00')->expired()->create();

            $this->assertNull($service->priceFor(null));
        });
    }

    public function test_no_se_solapan_dos_vigencias_del_mismo_servicio_y_sede(): void
    {
        $this->enTransaccion(function (): void {
            $service = Service::factory()->create();

            ServicePrice::factory()->for($service)->create([
                'valid_from' => '2026-01-01',
                'valid_to' => '2026-06-30',
            ]);

            $threw = false;

            try {
                DB::transaction(fn () => ServicePrice::factory()->for($service)->create([
                    'valid_from' => '2026-06-01',
                    'valid_to' => '2026-12-31',
                ]));
            } catch (QueryException) {
                $threw = true;
            }

            $this->assertTrue($threw, 'La restricción EXCLUDE debe impedir el solapamiento.');
        });
    }

    public function test_si_el_servicio_no_tiene_precio_vigente_devuelve_null(): void
    {
        $this->enTransaccion(function (): void {
            $service = Service::factory()->create();

            $this->assertNull($service->priceFor(null));
            $this->assertNull($service->priceFor(null, Carbon::today()));
        });
    }

    public function test_el_precio_se_convierte_a_centavos_exactos(): void
    {
        $this->enTransaccion(function (): void {
            $service = Service::factory()->create();
            $price = ServicePrice::factory()->for($service)->price('1234.56')->create();

            $this->assertSame(123456, $price->toMoney()->cents);
            $this->assertSame('Bs 1.234,56', $price->formatted());
        });
    }
}
