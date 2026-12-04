<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Filament\Resources\MedicalConsultations\Pages\ViewMedicalConsultation;
use App\Models\Appointment;
use App\Models\AuditEvent;
use App\Models\Doctor;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\Site;
use App\Models\User;
use App\Support\Audit\ClinicalCrossSiteAccess;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * P1-M: historia clínica compartida entre sedes (decisión A).
 *
 * Un médico de Norte puede consultar la historia y las consultas de un paciente
 * atendido en Central. No es un agujero: es la regla clínica, y la lectura entre
 * sedes queda registrada en `audit_events` con operación `READ`.
 */
class HistoriaClinicaCompartidaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');
        Filament::setCurrentPanel('admin');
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

    private function medicoDeNorte(): User
    {
        /** @var User $user */
        $user = User::query()->where('email', 'medico.norte@sigcm.local')->firstOrFail();
        $user->syncRoles(['medico']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }

    /**
     * Consulta firmada en la sede indicada, con su cita de origen.
     */
    private function consultaEn(Site $site): MedicalConsultation
    {
        $doctor = Doctor::query()->orderBy('id')->firstOrFail();

        $appointment = Appointment::factory()->create([
            'patient_id' => Patient::query()->orderBy('id')->value('id'),
            'doctor_id' => $doctor->id,
            'site_id' => $site->id,
        ]);

        /** @var MedicalConsultation $consultation */
        $consultation = MedicalConsultation::factory()->signed()->create([
            'patient_id' => $appointment->patient_id,
            'doctor_id' => $doctor->id,
            'appointment_id' => $appointment->id,
            'chief_complaint' => 'Control en '.$site->name,
        ]);

        return $consultation;
    }

    public function test_un_medico_de_norte_lee_la_consulta_de_central(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $medico = $this->medicoDeNorte();
            $consulta = $this->consultaEn($sedes['central']);

            $this->actingAs($medico);

            // La lectura clínica no está acotada por sede.
            $this->assertTrue($medico->can('view', $consulta), 'La historia clínica es compartida entre sedes.');

            Livewire::test(ViewMedicalConsultation::class, ['record' => $consulta->getRouteKey()])
                ->assertOk()
                ->assertSee($consulta->chief_complaint);
        });
    }

    public function test_la_lectura_entre_sedes_queda_auditada(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $medico = $this->medicoDeNorte();
            $consulta = $this->consultaEn($sedes['central']);

            $this->actingAs($medico);

            Livewire::test(ViewMedicalConsultation::class, ['record' => $consulta->getRouteKey()])->assertOk();

            $event = AuditEvent::query()
                ->where('entity_name', 'medical_consultations')
                ->where('entity_id', $consulta->id)
                ->where('operation', ClinicalCrossSiteAccess::OPERATION)
                ->latest('id')
                ->first();

            $this->assertInstanceOf(AuditEvent::class, $event, 'La lectura entre sedes debe dejar rastro.');
            $this->assertSame((int) $medico->id, (int) $event->actor_user_id);
            $this->assertSame('cross_site_read', $event->changed_fields['access'] ?? null);
            $this->assertSame([(int) $sedes['central']->id], $event->changed_fields['record_site_ids'] ?? null);
            $this->assertSame([(int) $sedes['norte']->id], $event->changed_fields['actor_site_ids'] ?? null);
        });
    }

    public function test_la_lectura_dentro_de_la_misma_sede_no_genera_ruido(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $medico = $this->medicoDeNorte();
            $consulta = $this->consultaEn($sedes['norte']);

            $this->actingAs($medico);

            Livewire::test(ViewMedicalConsultation::class, ['record' => $consulta->getRouteKey()])->assertOk();

            $this->assertSame(
                0,
                AuditEvent::query()
                    ->where('entity_name', 'medical_consultations')
                    ->where('entity_id', $consulta->id)
                    ->where('operation', ClinicalCrossSiteAccess::OPERATION)
                    ->count(),
                'Solo se auditan las lecturas entre sedes.',
            );
        });
    }

    public function test_la_escritura_clinica_sigue_acotada_al_medico_de_la_consulta(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $medico = $this->medicoDeNorte();
            $consulta = $this->consultaEn($sedes['central']);

            $this->actingAs($medico);

            // Puede leer la historia ajena, pero no editarla ni firmarla.
            $this->assertTrue($medico->can('view', $consulta));
            $this->assertFalse(
                $medico->can('update', $consulta),
                'La historia compartida no autoriza a editar la consulta de otro médico.',
            );
        });
    }
}
