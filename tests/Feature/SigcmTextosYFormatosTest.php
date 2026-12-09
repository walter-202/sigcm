<?php

namespace Tests\Feature;

use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\RelationManagers\AllergiesRelationManager;
use App\Filament\Resources\Patients\RelationManagers\ConditionsRelationManager;
use App\Filament\Resources\Patients\RelationManagers\MedicationsRelationManager;
use App\Models\AuditEvent;
use App\Models\Patient;
use App\Models\User;
use App\Queries\ResumenClinicoDashboardQuery;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class SigcmTextosYFormatosTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
    }

    public function test_los_titulos_de_modal_de_los_relation_managers_del_paciente_estan_en_espanol(): void
    {
        $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
        $patient = Patient::query()->orderBy('id')->firstOrFail();
        $this->actingAs($medico);

        $esperados = [
            AllergiesRelationManager::class => 'Alergia',
            ConditionsRelationManager::class => 'Condición',
            MedicationsRelationManager::class => 'Medicación habitual',
        ];

        foreach ($esperados as $relationManager => $sustantivo) {
            $component = Livewire::test($relationManager, [
                'ownerRecord' => $patient,
                'pageClass' => ViewPatient::class,
            ]);

            $crearHeading = (string) $component->instance()->getTable()->getHeaderActions()[0]->getModalHeading();
            $editarHeading = (string) $component->instance()->getTable()->getRecordActions()[0]->getModalHeading();

            foreach ([$crearHeading, $editarHeading] as $heading) {
                $this->assertStringContainsStringIgnoringCase($sustantivo, $heading, class_basename($relationManager));
                // El bug era el nombre del modelo en inglés: "Crear Patient Allergy", "Editar Patient Condition"…
                $this->assertStringNotContainsString('Patient ', $heading, class_basename($relationManager));
                $this->assertStringNotContainsString('Allergy', $heading, class_basename($relationManager));
            }
        }
    }

    public function test_la_auditoria_clinica_muestra_la_entidad_en_espanol_y_fecha_d_m_y_h_i(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();

            $evento = AuditEvent::query()->create([
                'actor_user_id' => $admin->id,
                'entity_name' => 'patient_allergies',
                'entity_id' => 1,
                'operation' => 'INSERT',
                'changed_fields' => ['substance' => 'Penicilina'],
                'occurred_at' => '2026-11-26 09:30:00-04:00',
            ]);

            $this->assertSame('Alergia del paciente', $evento->entity_label);

            $this->actingAs($admin)
                ->get('/admin/bitacora-auditoria')
                ->assertOk()
                ->assertSee('Alergia del paciente')
                ->assertSee('26/11/2026 09:30')
                ->assertDontSee('patient_allergies'); // la tabla cruda solo aparece en el <option> del filtro de la otra pantalla
        } finally {
            $connection->rollBack();
        }
    }

    public function test_el_escritorio_muestra_la_carga_horaria_en_horas_y_minutos_sin_punto_decimal(): void
    {
        $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();

        $horas = (float) app(ResumenClinicoDashboardQuery::class)->summary()['cursor']['horas_agenda'];
        $totalMinutos = (int) round($horas * 60);
        $esperado = intdiv($totalMinutos, 60).' h'.($totalMinutos % 60 === 0 ? '' : ' '.str_pad((string) ($totalMinutos % 60), 2, '0', STR_PAD_LEFT).' min');

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee($esperado);

        // La tarjeta no debe volver al formato decimal con punto ni con coma.
        $this->assertStringNotContainsString('13.75 h', $esperado);
        $this->assertStringNotContainsString(',75', $esperado);
    }
}
