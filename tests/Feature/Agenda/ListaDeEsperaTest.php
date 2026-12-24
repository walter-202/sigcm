<?php

declare(strict_types=1);

namespace Tests\Feature\Agenda;

use App\Actions\Appointments\CancelarCita;
use App\Actions\Appointments\ListaDeEspera;
use App\Actions\Appointments\ReprogramarCita;
use App\Data\Appointments\ReprogramarCitaData;
use App\Filament\Resources\Appointments\Pages\CreateAppointment;
use App\Filament\Resources\Appointments\Pages\ViewAppointment;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Site;
use App\Models\User;
use App\Support\Sites\CurrentSite;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Agenda\Concerns\CleansClinicSchedule;
use Tests\TestCase;
use Walter\Waitlist\Contracts\SlotAvailabilityChecker;
use Walter\Waitlist\Enums\WaitlistStatus;
use Walter\Waitlist\Filament\Resources\WaitlistEntries\Pages\ListWaitlistEntries;
use Walter\Waitlist\Filament\Resources\WaitlistEntries\WaitlistEntryResource;
use Walter\Waitlist\Models\WaitlistEntry;
use Walter\Waitlist\Services\WaitlistService;

final class ListaDeEsperaTest extends TestCase
{
    use CleansClinicSchedule;

    private function escenario(callable $test): void
    {
        $db = DB::connection('pgsql');
        $db->beginTransaction();
        try {
            Carbon::setTestNow(Carbon::parse('2026-12-28 08:00:00', 'America/La_Paz'));
            $this->resetClinicSchedule();
            Filament::setCurrentPanel('admin');
            $site = Site::query()->orderBy('id')->firstOrFail();
            $user = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $user->sites()->sync([$site->id]);
            $this->actingAs($user);
            app(CurrentSite::class)->set($site->id);
            $doctor = Doctor::factory()->create(['is_active' => true]);
            $doctor->sites()->sync([$site->id]);
            $appointment = Appointment::factory()->create([
                'doctor_id' => $doctor->id, 'site_id' => $site->id, 'created_by_user_id' => $user->id,
                'starts_at' => '2026-12-28 10:10:00', 'ends_at' => '2026-12-28 10:40:00',
            ]);
            $patient = Patient::factory()->create(['is_active' => true]);
            $test($user, $appointment, $patient);
        } finally {
            $db->rollBack();
            Carbon::setTestNow();
        }
    }

    public function test_recepcion_inscribe_cancela_y_confirma_manualmente_desde_la_oferta(): void
    {
        $this->escenario(function (User $user, Appointment $appointment, Patient $patient): void {
            $page = Livewire::test(ViewAppointment::class, ['record' => $appointment->getRouteKey()]);
            $page->assertActionVisible('listaEspera')->callAction('listaEspera', ['patient_id' => $patient->id])->assertHasNoActionErrors();
            $entry = WaitlistEntry::query()->where('subscriber_id', $patient->id)->sole();
            $this->assertSame(WaitlistStatus::Waiting, $entry->status);
            $page->callAction('listaEspera', ['patient_id' => $patient->id]);
            $this->assertSame(1, WaitlistEntry::query()->where('subscriber_id', $patient->id)->count());
            $this->artisan('waitlist:process')->assertSuccessful();
            $this->assertSame(WaitlistStatus::Waiting, $entry->refresh()->status);
            $page->callAction('cancelarCita', ['reason' => 'Cambio de horario'])->assertHasNoActionErrors();
            $this->assertSame(WaitlistStatus::Offered, $entry->refresh()->status);
            $this->assertFalse(Appointment::query()->where('patient_id', $patient->id)->exists());
            $alert = $user->notifications()->get()->sole(fn ($n) => $n->data['title'] === __('espera.title'));
            $this->assertStringNotContainsString($patient->full_name, json_encode($alert->data, JSON_UNESCAPED_UNICODE));
            Livewire::test(ListWaitlistEntries::class)->assertCanSeeTableRecords([$entry])
                ->assertSee($patient->full_name)->assertSee($appointment->doctor->full_name)->assertTableActionVisible('prepararCita', $entry);
            Livewire::withQueryParams(['waitlist' => $entry->id])->test(CreateAppointment::class)
                ->assertFormSet(['patient_id' => $patient->id, 'doctor_id' => $appointment->doctor_id,
                    'starts_at' => '2026-12-28 10:10', 'ends_at' => '2026-12-28 10:40'])
                ->fillForm(['reason' => 'Reserva manual'])->call('create')->assertHasNoFormErrors();
            $this->assertSame(WaitlistStatus::Booked, $entry->refresh()->status);
            $this->assertSame((string) Appointment::query()->where('patient_id', $patient->id)->sole()->id, $entry->booked_reference);
        });
    }

    public function test_reprogramar_libera_la_hora_anterior_y_el_vencimiento_respeta_fifo(): void
    {
        $this->escenario(function (User $user, Appointment $appointment, Patient $patient): void {
            $list = app(ListaDeEspera::class);
            $first = $list->inscribir($user, $appointment, $patient->id);
            $second = $list->inscribir($user, $appointment, Patient::factory()->create(['is_active' => true])->id);
            app(ReprogramarCita::class)->handle($appointment, $user->id, new ReprogramarCitaData(
                '2026-12-28 10:40:00', '2026-12-28 11:10:00', 'Horario posterior'));
            $this->assertSame(WaitlistStatus::Offered, $first->refresh()->status);
            $this->assertSame(WaitlistStatus::Waiting, $second->refresh()->status);
            Carbon::setTestNow($first->offer_expires_at);
            $this->artisan('waitlist:process')->assertSuccessful();
            $this->assertSame(WaitlistStatus::Expired, $first->refresh()->status);
            $this->assertSame(WaitlistStatus::Offered, $second->refresh()->status);
            $this->assertSame(0, app(WaitlistService::class)->processDue()['offered']);
        });
    }

    public function test_una_oferta_vencida_con_el_formulario_abierto_no_crea_cita(): void
    {
        $this->escenario(function (User $user, Appointment $appointment, Patient $patient): void {
            $entry = app(ListaDeEspera::class)->inscribir($user, $appointment, $patient->id);
            app(CancelarCita::class)->handle($appointment, $user->id, 'Cambio de planes');
            $form = Livewire::withQueryParams(['waitlist' => $entry->id])->test(CreateAppointment::class);
            Carbon::setTestNow($entry->refresh()->offer_expires_at);
            $form->fillForm(['reason' => 'Confirmación tardía'])->call('create')->assertHasFormErrors(['starts_at']);
            $this->assertFalse(Appointment::query()->where('patient_id', $patient->id)->exists());
        });
    }

    public function test_busca_los_nombres_visibles_del_paciente_y_del_medico_solo_en_la_sede_activa(): void
    {
        $this->escenario(function (User $user, Appointment $appointment, Patient $patient): void {
            $patient->update(['first_names' => 'Aurora', 'last_names' => 'Temprano']);
            $appointment->doctor->update(['first_names' => 'Carlos', 'last_names' => 'Mendoza']);
            $entry = app(ListaDeEspera::class)->inscribir($user, $appointment, $patient->id);
            $foreign = $entry->replicate();
            $foreign->forceFill(['site_id' => Site::factory()->create()->id])->save();

            $page = Livewire::test(ListWaitlistEntries::class);
            foreach (['aurora temprano', 'MENDOZA', 'doctor:'.$appointment->doctor_id] as $term) {
                $page->searchTable($term)
                    ->assertCanSeeTableRecords([$entry])
                    ->assertCanNotSeeTableRecords([$foreign]);
            }
            $page->searchTable('InexistenteQA')->assertCanNotSeeTableRecords([$entry, $foreign]);
        });
    }

    public function test_lista_y_procesamiento_manual_respetan_sede_y_rol(): void
    {
        $this->escenario(function (User $user, Appointment $appointment, Patient $patient): void {
            $entry = app(ListaDeEspera::class)->inscribir($user, $appointment, $patient->id);
            $other = Site::factory()->create();
            $foreign = $entry->replicate();
            $foreign->forceFill(['site_id' => $other->id, 'slot_starts_at' => now()->subHour(), 'slot_ends_at' => now()->subMinutes(30)])->save();
            Livewire::test(ListWaitlistEntries::class)->assertCanSeeTableRecords([$entry])
                ->assertCanNotSeeTableRecords([$foreign])->callAction('processDue');
            $this->assertSame(WaitlistStatus::Waiting, $foreign->refresh()->status);
            app(CurrentSite::class)->set($other->id);
            $this->assertFalse(WaitlistEntryResource::canAccess());
            $this->assertFalse(WaitlistEntryResource::getEloquentQuery()->exists());
            app(CurrentSite::class)->set($appointment->site_id);
            $this->actingAs(User::query()->where('email', 'medico@sigcm.local')->firstOrFail());
            $this->assertFalse(WaitlistEntryResource::canAccess());
            Livewire::test(ListWaitlistEntries::class)->assertForbidden();
        });
    }

    public function test_no_ofrece_un_intervalo_ocupado_en_otra_sede_o_fuera_de_horario(): void
    {
        $this->escenario(function (User $user, Appointment $appointment, Patient $patient): void {
            $other = Site::factory()->create();
            $appointment->doctor->sites()->attach($other->id);
            $slots = app(SlotAvailabilityChecker::class);
            $key = 'doctor:'.$appointment->doctor_id;
            $this->assertFalse($slots->isAvailable($other->id, $key, $appointment->starts_at, $appointment->ends_at));
            $this->assertFalse($slots->isAvailable($other->id, $key, now()->setTime(22, 0), now()->setTime(23, 0)));
            $this->assertTrue($slots->isAvailable($other->id, $key, $appointment->ends_at, $appointment->ends_at->copy()->addMinutes(30)));
        });
    }
}
