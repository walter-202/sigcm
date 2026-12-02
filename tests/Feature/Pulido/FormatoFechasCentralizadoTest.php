<?php

declare(strict_types=1);

namespace Tests\Feature\Pulido;

use App\Filament\Resources\Appointments\Pages\ListAppointments;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\User;
use App\Providers\FilamentDateFormattingServiceProvider;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Los formatos de fecha de la interfaz salen de un único provider: d/m/Y y
 * d/m/Y H:i en la zona America/La_Paz, tanto en columnas como en selectores.
 */
class FormatoFechasCentralizadoTest extends TestCase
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

    public function test_el_provider_declara_los_formatos_y_la_zona_de_la_clinica(): void
    {
        $this->assertSame('d/m/Y', FilamentDateFormattingServiceProvider::DATE_FORMAT);
        $this->assertSame('d/m/Y H:i', FilamentDateFormattingServiceProvider::DATE_TIME_FORMAT);
        $this->assertSame('America/La_Paz', FilamentDateFormattingServiceProvider::timezone());
    }

    public function test_las_columnas_de_citas_usan_d_m_y_h_i_sin_declararlo(): void
    {
        $this->actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail());

        $table = Livewire::test(ListAppointments::class)
            ->instance()
            ->getTable();

        $this->assertSame('d/m/Y H:i', $table->getDefaultDateTimeDisplayFormat());
        $this->assertSame('d/m/Y', $table->getDefaultDateDisplayFormat());
    }

    public function test_la_columna_de_inicio_renderiza_d_m_y_h_i_en_la_zona_de_la_paz(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $this->actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail());
            $appointment = Appointment::query()->orderBy('id')->firstOrFail();

            $table = Livewire::test(ListAppointments::class)->instance()->getTable();
            $column = $table->getColumns()['starts_at'];
            $esperado = $appointment->starts_at
                ->copy()
                ->setTimezone('America/La_Paz')
                ->format('d/m/Y H:i');

            $this->assertSame($esperado, $column->formatState($appointment->starts_at));
        } finally {
            $connection->rollBack();
        }
    }

    public function test_los_selectores_de_fecha_usan_control_propio_y_formato_d_m_y(): void
    {
        $picker = DateTimePicker::make('starts_at');

        $this->assertFalse($picker->isNative());
        $this->assertSame('d/m/Y H:i', $picker->getDisplayFormat());
        $this->assertSame('America/La_Paz', $picker->getTimezone());

        $datePicker = DatePicker::make('birth_date');

        $this->assertFalse($datePicker->isNative());
        $this->assertSame('d/m/Y', $datePicker->getDisplayFormat());
    }

    public function test_las_entradas_de_infolist_heredan_el_mismo_formato(): void
    {
        $this->actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail());

        Livewire::test(ViewPatient::class, ['record' => 1])
            ->assertOk()
            ->assertSee(
                Patient::query()->findOrFail(1)->birth_date?->format('d/m/Y') ?? '',
            );
    }
}
