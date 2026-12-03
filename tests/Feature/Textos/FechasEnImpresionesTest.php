<?php

declare(strict_types=1);

namespace Tests\Feature\Textos;

use App\Models\MedicalConsultation;
use App\Models\Prescription;
use App\Models\User;
use App\Support\Formatting\PrintableFormat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Las impresiones no pasan por el proveedor de formatos de Filament: deben
 * mostrar fechas `d/m/Y H:i` en hora de Bolivia aunque la sesión de PostgreSQL
 * o el servidor estén en otra zona.
 */
class FechasEnImpresionesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
    }

    protected function tearDown(): void
    {
        DB::purge('pgsql');

        parent::tearDown();
    }

    public function test_el_formato_de_impresion_usa_la_zona_de_la_clinica(): void
    {
        $momento = CarbonImmutable::parse('2026-12-04T18:45:00+00:00');

        $this->assertSame('America/La_Paz', PrintableFormat::timezone());
        // 18:45 UTC son las 14:45 en Bolivia.
        $this->assertSame('04/12/2026 14:45', PrintableFormat::dateTime($momento));
        $this->assertSame('04/12/2026', PrintableFormat::date($momento));
        $this->assertSame('—', PrintableFormat::dateTime(null));
        $this->assertSame('Borrador', PrintableFormat::dateTime(null, 'Borrador'));
    }

    public function test_la_impresion_de_la_consulta_muestra_fechas_d_m_y_h_i(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $consultation = MedicalConsultation::query()->orderBy('id')->firstOrFail();

            $esperado = PrintableFormat::dateTime($consultation->occurred_at);

            $this->actingAs($admin)
                ->get(route('sigcm.print.consultation', $consultation))
                ->assertOk()
                ->assertSee($esperado)
                ->assertDontSee($consultation->occurred_at->toIso8601String());
        } finally {
            $connection->rollBack();
        }
    }

    public function test_la_impresion_de_la_receta_muestra_fechas_d_m_y_h_i(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $prescription = Prescription::query()->orderBy('id')->firstOrFail();

            $respuesta = $this->actingAs($admin)
                ->get(route('sigcm.print.prescription', $prescription))
                ->assertOk();

            if ($prescription->issued_at !== null) {
                $respuesta->assertSee(PrintableFormat::dateTime($prescription->issued_at));
            } else {
                $respuesta->assertSee(__('sigcm.print.draft'));
            }

            $respuesta->assertDontSee('2026-');
        } finally {
            $connection->rollBack();
        }
    }
}
