<?php

declare(strict_types=1);

namespace Tests\Feature\Clinical;

use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\RelationManagers\DocumentsRelationManager;
use App\Models\AccessEvent;
use App\Models\ClinicalDocument;
use App\Models\Patient;
use App\Models\User;
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

final class ClinicalDocumentIntegrityTest extends TestCase
{
    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'pgsql', 'filesystems.clinical_documents' => 's3']);
        DB::purge('pgsql');
        DB::beginTransaction();
        $this->beforeApplicationDestroyed(static fn () => DB::rollBack());
        Filament::setCurrentPanel('admin');
        $doctor = User::whereEmail('medico@sigcm.local')->firstOrFail();
        $this->actingAs($doctor);
        app(CurrentSite::class)->set($doctor->sites()->firstOrFail()->id);
        $this->patient = Patient::factory()->create();
        Storage::fake('s3');
        Storage::fake('local');
    }

    private function upload(): ClinicalDocument
    {
        $file = UploadedFile::fake()->createWithContent('prueba.pdf', "%PDF-1.4\nQA\n%%EOF");
        Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $this->patient, 'pageClass' => ViewPatient::class])
            ->callTableAction('create', data: ['document_type' => 'estudio_imagen', 'storage_path' => $file])
            ->assertHasNoTableActionErrors();

        return $this->patient->documents()->sole();
    }

    public function test_descarga_los_bytes_originales_del_disco_privado_aunque_cambie_la_configuracion(): void
    {
        $doc = $this->upload();
        $bytes = "%PDF-1.4\nQA\n%%EOF";
        $this->assertSame('s3', $doc->storage_disk);
        $this->assertSame(hash('sha256', $bytes), $doc->sha256);
        $this->assertSame(strlen($bytes), $doc->size_bytes);
        $this->assertSame('application/pdf', $doc->mime_type);
        Storage::disk('local')->assertMissing($doc->storage_path);
        // Reiniciar el adaptador con la misma raíz privada del disco de prueba.
        $root = Storage::disk('s3')->path('');
        Storage::forgetDisk('s3');
        Storage::set('s3', Storage::createLocalDriver(['root' => $root]));
        config(['filesystems.clinical_documents' => 'local']);
        Storage::disk('local')->put($doc->storage_path, 'otro archivo');
        Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $this->patient, 'pageClass' => ViewPatient::class])
            ->callTableAction('descargar', $doc)
            ->assertFileDownloaded(basename($doc->storage_path), $bytes, 'application/pdf');
    }

    public function test_el_disco_local_sigue_admitiendo_nuevas_cargas_con_huella(): void
    {
        config(['filesystems.clinical_documents' => 'local']);
        $doc = $this->upload();

        $this->assertSame('local', $doc->storage_disk);
        Storage::disk('local')->assertExists($doc->storage_path);
        $this->assertSame(hash('sha256', Storage::disk('local')->get($doc->storage_path)), $doc->sha256);
        Storage::disk('s3')->assertMissing($doc->storage_path);
    }

    public function test_rechaza_la_sustitucion_del_mismo_tamano_y_la_ausencia_sin_exponer_la_ruta(): void
    {
        $doc = $this->upload();
        Storage::disk('s3')->put($doc->storage_path, "%PDF-1.4\nQB\n%%EOF");
        foreach (['clinical_document_mismatch', 'clinical_document_unavailable'] as $resource) {
            Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $this->patient, 'pageClass' => ViewPatient::class])
                ->callTableAction('descargar', $doc)
                ->assertNoFileDownloaded()
                ->assertNotified(__('accesos.document_error'));
            $event = AccessEvent::where('resource', $resource)->where('record_id', $doc->id)->sole();
            $this->assertSame('download', $event->action);
            $this->assertSame($this->patient->id, $event->patient_id);
            $this->assertStringNotContainsString($doc->storage_path, $event->toJson());
            $this->assertStringNotContainsString($doc->sha256, $event->toJson());
            Storage::disk('s3')->delete($doc->storage_path);
        }
    }
}
