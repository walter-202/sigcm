<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Filament\Pages\AccesosClinicos;
use App\Filament\Resources\MedicalConsultations\Pages\ViewMedicalConsultation;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\RelationManagers\DocumentsRelationManager;
use App\Models\AccessEvent;
use App\Models\ClinicalDocument;
use App\Models\MedicalConsultation;
use App\Models\User;
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

final class AccesosClinicosTest extends TestCase
{
    private User $doctor;

    private MedicalConsultation $consulta;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
        DB::beginTransaction();
        $this->beforeApplicationDestroyed(static fn () => DB::rollBack());
        $this->doctor = User::whereEmail('medico@sigcm.local')->firstOrFail();
        $this->actingAs($this->doctor);
        app(CurrentSite::class)->set($this->doctor->sites()->firstOrFail()->id);
        $this->consulta = MedicalConsultation::factory()->signed()->create([
            'doctor_id' => $this->doctor->doctor->id,
            'chief_complaint' => 'Texto ficticio que debe quedar fuera de la bitácora',
        ]);
    }

    public function test_la_lectura_local_y_la_impresion_son_distintas_sin_copiar_contenido(): void
    {
        $record = $this->consulta;
        Livewire::test(ViewMedicalConsultation::class, ['record' => $record->id])->assertOk();
        $this->get(route('sigcm.print.consultation', $record))->assertOk();

        $events = AccessEvent::where('resource', 'medical_consultations')->where('record_id', $record->id)->orderBy('id')->get();
        $this->assertSame(['view', 'print'], $events->pluck('action')->all());
        $this->assertSame($record->patient_id, $events->first()->patient_id);
        $this->assertSame($this->doctor->id, $events->first()->actor_user_id);
        $this->assertSame(app(CurrentSite::class)->id(), $events->first()->site_id);
        $this->assertStringContainsString('medico', $events->first()->actor_roles);
        $this->assertStringNotContainsString($record->chief_complaint, $events->toJson());
    }

    public function test_recepcion_no_lee_la_bitacora_ni_genera_una_impresion_denegada(): void
    {
        $this->actingAs(User::whereEmail('recepcion@sigcm.local')->firstOrFail());
        $this->get(route('sigcm.print.consultation', $this->consulta))->assertForbidden();
        $this->get(AccesosClinicos::getUrl())->assertForbidden();
        $this->assertFalse(AccesosClinicos::canAccess());
        $this->assertDatabaseMissing('access_events', ['resource' => 'medical_consultations', 'record_id' => $this->consulta->id]);
    }

    public function test_admin_consulta_y_filtra_eventos_sin_ocultar_sus_propias_lecturas(): void
    {
        $this->actingAs(User::whereEmail('admin@sigcm.local')->firstOrFail());
        Livewire::test(ViewPatient::class, ['record' => $this->consulta->patient_id])->assertOk();
        $row = AccessEvent::where('resource', 'patients')->where('patient_id', $this->consulta->patient_id)->latest('id')->firstOrFail();
        $this->assertSame(auth()->id(), $row->actor_user_id);
        Livewire::test(AccesosClinicos::class)->assertOk()
            ->assertCanSeeTableRecords([$row])
            ->filterTable('patient', ['patient_id' => $this->consulta->patient_id])
            ->assertSee(__('accesos.patient').' #'.$this->consulta->patient_id)
            ->assertCanSeeTableRecords([$row])
            ->filterTable('action', 'print')->assertCanNotSeeTableRecords([$row]);
    }

    public function test_la_descarga_registra_el_id_del_documento_sin_su_ruta(): void
    {
        Storage::fake('local');
        $doc = ClinicalDocument::factory()->create([
            'patient_id' => $this->consulta->patient_id, 'consultation_id' => $this->consulta->id,
            'storage_path' => 'documentos/sintetico-qa.pdf',
        ]);
        Storage::disk('local')->put($doc->storage_path, 'Documento sintético QA');
        Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $this->consulta->patient, 'pageClass' => ViewPatient::class])
            ->callTableAction('descargar', $doc)->assertFileDownloaded('sintetico-qa.pdf');
        $row = AccessEvent::where('resource', 'clinical_documents')->where('record_id', $doc->id)->where('action', 'download')->sole();
        $this->assertStringNotContainsString($doc->storage_path, $row->toJson());
    }

    public function test_postgres_impide_modificar_o_eliminar_las_lecturas(): void
    {
        Livewire::test(ViewMedicalConsultation::class, ['record' => $this->consulta->id])->assertOk();
        $row = AccessEvent::where('resource', 'medical_consultations')->where('record_id', $this->consulta->id)->sole();
        foreach (['update', 'delete'] as $action) {
            try {
                DB::transaction(fn () => $action === 'delete'
                    ? AccessEvent::whereKey($row->id)->delete()
                    : AccessEvent::whereKey($row->id)->update(['action' => 'print']));
                $this->fail('No se debe poder alterar el evento');
            } catch (QueryException $error) {
                $this->assertSame('55000', (string) $error->getCode());
            }
        }
        $this->assertSame('view', $row->fresh()->action);
    }
}
