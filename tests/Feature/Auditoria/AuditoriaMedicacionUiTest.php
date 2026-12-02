<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\RelationManagers\MedicationsRelationManager;
use App\Models\AuditEvent;
use App\Models\Patient;
use App\Models\PatientMedication;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class AuditoriaMedicacionUiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
    }

    public function test_registrar_medicacion_habitual_desde_la_ficha_del_paciente_queda_en_la_bitacora(): void
    {
        $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $patient = Patient::factory()->create();

            $this->actingAs($medico);

            Livewire::test(MedicationsRelationManager::class, [
                'ownerRecord' => $patient,
                'pageClass' => ViewPatient::class,
            ])
                ->callTableAction('create', data: [
                    'medication_name' => 'Enalapril 10 mg',
                    'dose' => '1 comprimido',
                    'frequency' => 'Cada 24 horas',
                    'status' => 'active',
                    'source' => 'patient_report',
                ])
                ->assertHasNoTableActionErrors();

            $medicacion = PatientMedication::query()
                ->where('patient_id', $patient->id)
                ->where('medication_name', 'Enalapril 10 mg')
                ->firstOrFail();

            $evento = AuditEvent::query()
                ->where('entity_name', 'patient_medications')
                ->where('entity_id', $medicacion->id)
                ->where('operation', 'INSERT')
                ->first();

            $this->assertNotNull($evento, 'Registrar medicación habitual debe dejar rastro en la bitácora.');
            $this->assertSame($medico->id, $evento->actor_user_id);
        } finally {
            $connection->rollBack();
        }
    }
}
