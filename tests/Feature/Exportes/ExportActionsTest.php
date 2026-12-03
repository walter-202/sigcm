<?php

declare(strict_types=1);

namespace Tests\Feature\Exportes;

use App\Filament\Exports\AuditEventExporter;
use App\Filament\Exports\PatientExporter;
use App\Filament\Resources\AuditEvents\Pages\ListAuditEvents;
use App\Filament\Resources\Patients\Pages\ListPatients;
use App\Models\AuditEvent;
use App\Models\User;
use App\Support\Exports\AuditExportRecorder;
use Filament\Actions\Action;
use Filament\Actions\ExportAction;
use Filament\Actions\Exports\ExportDispatcher;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Testing\ExportFake;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class ExportActionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    private function actingAsEmail(string $email): User
    {
        $user = User::query()->where('email', $email)->firstOrFail();

        $this->actingAs($user);

        return $user;
    }

    private function fakeExportDispatcher(): ExportFake
    {
        $fake = app(ExportFake::class);
        app()->instance(ExportDispatcher::class, $fake);

        return $fake;
    }

    public function test_la_tabla_de_pacientes_ofrece_export_nativo_y_lo_despacha(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $fake = $this->fakeExportDispatcher();

            $this->actingAsEmail('medico@sigcm.local');

            $component = Livewire::test(ListPatients::class);

            $action = $component->instance()->getTable()->getHeaderActions()[0] ?? null;

            $this->assertInstanceOf(ExportAction::class, $action);
            $this->assertSame('exportarPacientes', $action->getName());
            $this->assertSame(PatientExporter::class, $action->getExporter());

            $component->callTableAction('exportarPacientes', data: [
                'columnMap' => [
                    'id' => ['isEnabled' => true, 'label' => __('exportaciones.columns.id')],
                    'full_name' => ['isEnabled' => true, 'label' => __('exportaciones.columns.full_name')],
                ],
            ]);

            $fake->assertDispatched(PatientExporter::class);
            $this->assertSame(PatientExporter::class, Export::query()->firstOrFail()->exporter);
        } finally {
            $connection->rollBack();
        }
    }

    public function test_la_exportacion_de_la_bitacora_registra_un_evento_export_al_completarse(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $this->actingAsEmail('admin@sigcm.local');

            $fake = $this->fakeExportDispatcher();

            $eventsBefore = AuditEvent::query()->count();

            $component = Livewire::test(ListAuditEvents::class);

            $actions = collect($component->instance()->getTable()->getHeaderActions())
                ->keyBy(fn (Action $action): string => $action->getName());

            $exportAction = $actions->get('exportarAuditoria');

            $this->assertInstanceOf(ExportAction::class, $exportAction);
            $this->assertSame(AuditEventExporter::class, $exportAction->getExporter());

            $component->callTableAction('exportarAuditoria');

            $export = Export::query()->latest('id')->firstOrFail();

            $this->assertSame(AuditEventExporter::class, $export->exporter);

            // Al despachar todavía no hay evento: el registro ocurre al completarse.
            $this->assertSame($eventsBefore, AuditEvent::query()->count());

            $export->completed_at = now();
            $export->save();

            $this->assertSame($eventsBefore + 1, AuditEvent::query()->count());

            $event = AuditEvent::query()->latest('id')->firstOrFail();

            $this->assertSame(AuditExportRecorder::OPERATION, $event->operation);
            $this->assertSame(AuditExportRecorder::EXPORTED_ENTITY, $event->entity_name);
            $this->assertSame($export->id, $event->entity_id);
            $this->assertSame($export->total_rows, $event->changed_fields['row_count']);
            $this->assertSame('audit_events', $event->changed_fields['exported_entity']);

            // Guardar de nuevo sin cambiar `completed_at` no duplica el evento.
            $export->successful_rows = $export->total_rows;
            $export->save();

            $this->assertSame($eventsBefore + 1, AuditEvent::query()->count());

            $fake->assertDispatched(AuditEventExporter::class);
        } finally {
            $connection->rollBack();
        }
    }

    public function test_el_export_de_la_bitacora_no_desplaza_el_evento_mas_antiguo_y_registra_un_solo_export(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $admin = $this->actingAsEmail('admin@sigcm.local');

            $existing = AuditEvent::query()->count();

            for ($i = 1; $i <= 15; $i++) {
                AuditEvent::query()->create([
                    'actor_user_id' => $admin->getKey(),
                    'entity_name' => 'patients',
                    'entity_id' => $i,
                    'operation' => 'UPDATE',
                    'changed_fields' => ['reason' => "evento-{$i}"],
                    'occurred_at' => now()->subMinutes(15 - $i),
                ]);
            }

            $total = $existing + 15;

            // Conjunto exacto que el job habría exportado antes de completar.
            $beforeCompletion = AuditEvent::query()->orderBy('id')->limit($total)->pluck('id')->all();

            $this->assertCount($total, $beforeCompletion);
            $this->assertSame(AuditEvent::query()->orderBy('id')->value('id'), $beforeCompletion[0]);

            $export = app(Export::class);
            $export->user()->associate($admin);
            $export->exporter = AuditEventExporter::class;
            $export->file_disk = 'local';
            $export->total_rows = $total;
            $export->save();

            $export->completed_at = now();
            $export->save();

            // El evento EXPORT se suma al final y no desplaza a ninguno de los N
            // que ya estaban dentro del export (antes se perdía el id 1).
            $this->assertSame($total + 1, AuditEvent::query()->count());
            $this->assertSame(
                $beforeCompletion,
                AuditEvent::query()->orderBy('id')->limit($total)->pluck('id')->all(),
            );

            $this->assertSame(
                1,
                AuditEvent::query()
                    ->where('entity_name', AuditExportRecorder::EXPORTED_ENTITY)
                    ->where('entity_id', $export->getKey())
                    ->where('operation', AuditExportRecorder::OPERATION)
                    ->count(),
            );
        } finally {
            $connection->rollBack();
        }
    }

    public function test_medico_y_recepcion_no_pueden_exportar_la_bitacora(): void
    {
        foreach (['medico@sigcm.local', 'recepcion@sigcm.local'] as $email) {
            $this->flushSession();
            $this->actingAsEmail($email);

            // La página completa está vedada por permisos, así que ni siquiera existe
            // un botón de exportación que puedan invocar.
            Livewire::test(ListAuditEvents::class)->assertForbidden();
        }
    }

    public function test_el_registrador_ignora_exports_de_otras_tablas(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $user = $this->actingAsEmail('admin@sigcm.local');
            $eventsBefore = AuditEvent::query()->count();

            $export = app(Export::class);
            $export->user()->associate($user);
            $export->exporter = PatientExporter::class;
            $export->file_disk = 'local';
            $export->total_rows = 1;
            $export->save();

            $export->completed_at = now();
            $export->save();

            $this->assertSame($eventsBefore, AuditEvent::query()->count());
        } finally {
            $connection->rollBack();
        }
    }
}
