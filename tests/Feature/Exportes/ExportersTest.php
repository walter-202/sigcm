<?php

declare(strict_types=1);

namespace Tests\Feature\Exportes;

use App\Enums\AppointmentStatus;
use App\Filament\Exports\AppointmentExporter;
use App\Filament\Exports\AuditEventExporter;
use App\Filament\Exports\PatientExporter;
use App\Models\Appointment;
use App\Models\AuditEvent;
use App\Models\Patient;
use App\Support\Exports\CellValue;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ExportersTest extends TestCase
{
    /**
     * @param  class-string  $exporter
     * @return array<int, string>
     */
    private function labels(string $exporter): array
    {
        return array_map(
            fn ($column): string => (string) $column->getLabel(),
            $exporter::getColumns(),
        );
    }

    public function test_el_exportador_de_pacientes_expone_las_columnas_en_espanol(): void
    {
        $labels = $this->labels(PatientExporter::class);

        $this->assertSame([
            __('exportaciones.columns.id'),
            __('exportaciones.columns.full_name'),
            __('exportaciones.columns.document_type'),
            __('exportaciones.columns.document_number'),
            __('exportaciones.columns.birth_date'),
            __('exportaciones.columns.clinical_record'),
            __('exportaciones.columns.phone'),
            __('exportaciones.columns.is_active'),
            __('exportaciones.columns.created_at'),
        ], $labels);

        $this->assertSame(__('exportaciones.columns.full_name'), $labels[1]);
    }

    public function test_el_exportador_de_citas_formatea_las_fechas_como_d_m_y_h_i(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $appointment = Appointment::factory()->create([
                'starts_at' => '2026-11-25 13:00:00',
                'ends_at' => '2026-11-25 13:30:00',
                'status' => AppointmentStatus::Confirmed,
            ]);

            $row = AppointmentExporter::test()->export($appointment);

            $this->assertSame('25/11/2026 13:00', $row[3]);
            $this->assertSame('25/11/2026 13:30', $row[4]);
            $this->assertSame(AppointmentStatus::Confirmed->getLabel(), $row[5]);
            $this->assertSame(__('exportaciones.values.without_consultation'), $row[6]);
        } finally {
            $connection->rollBack();
        }
    }

    public function test_el_exportador_de_pacientes_formatea_la_fecha_de_nacimiento_sin_hora(): void
    {
        $patient = Patient::factory()->make(['birth_date' => '1990-03-08']);

        $row = PatientExporter::test()->export($patient);

        $this->assertSame('08/03/1990', $row[4]);
    }

    public function test_el_telefono_con_prefijo_internacional_se_exporta_intacto(): void
    {
        $patient = Patient::factory()->make(['phone' => '+591 71548210']);

        $row = PatientExporter::test()->export($patient);

        // Sin apóstrofo: un teléfono válido no es una fórmula.
        $this->assertSame('+591 71548210', $row[6]);
    }

    public function test_el_telefono_se_protege_si_el_valor_intenta_inyectar_una_formula(): void
    {
        $pacienteFormulas = [
            '=HYPERLINK("http://ejemplo.test","clic")',
            '@SUM(1+1)',
            '-2+3',
        ];

        foreach ($pacienteFormulas as $formula) {
            $patient = Patient::factory()->make(['phone' => $formula]);

            $row = PatientExporter::test()->export($patient);

            $this->assertSame("'".$formula, $row[6], "El valor [{$formula}] debe quedar protegido.");
        }

        $conTabulador = Patient::factory()->make(['phone' => "\t+591 71548210"]);

        $this->assertSame("'\t+591 71548210", PatientExporter::test()->export($conTabulador)[6]);
    }

    public function test_el_helper_de_telefono_escapa_solo_las_formulas(): void
    {
        $this->assertSame('+591 71548210', CellValue::phone('+591 71548210'));
        $this->assertSame('(4) 456-7890', CellValue::phone('(4) 456-7890'));
        $this->assertSame('71548210', CellValue::phone('71548210'));
        $this->assertSame('', CellValue::phone(''));
        $this->assertNull(CellValue::phone(null));

        $this->assertSame("'=HYPERLINK(\"http://ejemplo.test\")", CellValue::phone('=HYPERLINK("http://ejemplo.test")'));
        $this->assertSame("'+591 71548210'", CellValue::phone("+591 71548210'"));
        $this->assertSame("'@SUM(1+1)", CellValue::phone('@SUM(1+1)'));
        $this->assertSame("'-591 71548210", CellValue::phone('-591 71548210'));
    }

    public function test_el_exportador_de_bitacora_formatea_la_fecha_y_muestra_el_resumen_legible(): void
    {
        $event = AuditEvent::query()->orderBy('id')->firstOrFail();

        $row = AuditEventExporter::test()->export($event);

        $this->assertSame('#'.$event->id, $row[0]);
        $this->assertSame($event->operation, $row[1]);
        $this->assertSame($event->entity_label, $row[2]);
        $this->assertMatchesRegularExpression('/^\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}$/', (string) $row[6]);
    }

    public function test_los_exportadores_declaran_su_modelo_y_notificacion_de_cierre(): void
    {
        $export = app(Export::class);
        $export->total_rows = 7;
        $export->successful_rows = 7;

        $this->assertSame(Patient::class, PatientExporter::getModel());
        $this->assertSame(Appointment::class, AppointmentExporter::getModel());
        $this->assertSame(AuditEvent::class, AuditEventExporter::getModel());

        $this->assertSame(
            __('exportaciones.notifications.export_completed_body', ['count' => '7']),
            AuditEventExporter::getCompletedNotificationBody($export),
        );
    }
}
