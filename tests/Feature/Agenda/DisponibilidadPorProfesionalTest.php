<?php

declare(strict_types=1);

namespace Tests\Feature\Agenda;

use App\Actions\Appointments\ReprogramarCita;
use App\Actions\Appointments\ReservarCita;
use App\Data\Appointments\ReprogramarCitaData;
use App\Data\Appointments\ReservarCitaData;
use App\Filament\Clusters\Configuracion\Pages\AgendaSettingsPage;
use App\Filament\Resources\Appointments\Pages\CreateAppointment;
use App\Filament\Resources\Appointments\Pages\EditAppointment;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Site;
use App\Models\User;
use App\Settings\AgendaSettings;
use App\Support\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Feature\Agenda\Concerns\CleansClinicSchedule;
use Tests\TestCase;
use Walter\Waitlist\Contracts\SlotAvailabilityChecker;

final class DisponibilidadPorProfesionalTest extends TestCase
{
    use CleansClinicSchedule;

    private Site $site;

    private Doctor $doctor;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();

        $db = DB::connection('pgsql');
        $db->beginTransaction();
        $this->beforeApplicationDestroyed(fn () => $db->rollBack());
        $this->travelTo(now()->setDate(2030, 1, 7)->setTime(8, 0));
        $this->resetClinicSchedule();
        Filament::setCurrentPanel('admin');
        $this->site = Site::query()->orderBy('id')->firstOrFail();
        $user = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $user->sites()->sync([$this->site->id]);
        $this->actingAs($user);
        app(CurrentSite::class)->set($this->site->id);
        $this->doctor = Doctor::factory()->create(['is_active' => true]);
        $this->doctor->sites()->sync([$this->site->id]);
        $this->patient = Patient::factory()->create(['is_active' => true]);
    }

    private function available(string $from, string $until, ?Site $site = null): bool
    {
        return app(SlotAvailabilityChecker::class)->isAvailable(
            ($site ?? $this->site)->id, 'doctor:'.$this->doctor->id,
            CarbonImmutable::parse($from), CarbonImmutable::parse($until)
        );
    }

    private function reserve(string $from, string $until): Appointment
    {
        return app(ReservarCita::class)->handle(new ReservarCitaData(
            $this->patient->id, $this->doctor->id, $from, $until, auth()->id()
        ));
    }

    public function test_ajustes_filament_restringen_solo_al_medico_y_sede_indicados_y_conservan_el_horario_general(): void
    {
        $other = Site::factory()->create();
        $this->doctor->sites()->attach($other);
        $scope = ['site_id' => $this->site->id, 'doctor_id' => $this->doctor->id];
        $original = app(AgendaSettings::class)->openings;

        Livewire::actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail())
            ->test(AgendaSettingsPage::class)
            ->fillForm([
                'doctor_windows' => [$scope + ['weekday' => 1, 'opens_at' => '09:00', 'closes_at' => '12:00']],
                'closures' => [
                    $scope + ['date' => '2030-01-07', 'opens_at' => '10:00', 'closes_at' => '10:30'],
                    ['date' => '2030-01-08'],
                ],
            ])->call('save')->assertHasNoFormErrors();

        $settings = app(AgendaSettings::class);
        $settings->refresh();
        $this->assertEquals($original, $settings->openings);
        $this->assertCount(1, $settings->doctor_windows);
        $this->assertCount(2, $settings->closures);
        $this->assertTrue($this->available('09:30', '10:00'));
        $this->assertFalse($this->available('09:45', '10:15'));
        $this->assertTrue($this->available('10:30', '11:00'));
        $this->assertFalse($this->available('11:45', '12:15'));
        $this->assertFalse($this->available('2030-01-09 10:00', '2030-01-09 10:30'));
        $this->assertTrue($this->available('10:00', '10:30', $other));
        $this->assertTrue($this->available('13:00', '13:30', $other));
        $this->assertFalse($this->available('2030-01-08 10:00', '2030-01-08 10:30', $other));
    }

    public function test_cierres_invertidos_o_incompletos_no_se_guardan(): void
    {
        Livewire::actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail())
            ->test(AgendaSettingsPage::class)
            ->fillForm(['closures' => [
                ['date' => '2030-01-07', 'opens_at' => '12:00', 'closes_at' => '11:00'],
                ['date' => '2030-01-08', 'opens_at' => '09:00'],
            ]])->call('save')->assertHasFormErrors(['closures.0.closes_at', 'closures.1.closes_at']);

        $this->assertSame([], app(AgendaSettings::class)->closures);
    }

    public function test_sin_las_claves_nuevas_la_sede_mantiene_su_horario(): void
    {
        DB::table('settings')->where('group', 'agenda')->whereIn('name', ['doctor_windows', 'closures'])->delete();
        app()->forgetInstance(AgendaSettings::class);
        $this->assertTrue($this->available('10:00', '10:30'));
        $this->assertFalse($this->available('20:00', '20:30'));
        $this->assertSame('10:00', $this->reserve('10:00', '10:30')->starts_at->format('H:i'));
    }

    public function test_alta_y_espera_rechazan_un_turno_que_atraviesa_un_receso(): void
    {
        app(AgendaSettings::class)->fill(['openings' => [1 => [
            ['opens_at' => '08:00', 'closes_at' => '12:00'],
            ['opens_at' => '12:15', 'closes_at' => '18:00'],
        ]]])->save();

        $this->assertFalse($this->available('11:55', '12:25'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(__('ajustes.agenda.unavailable'));
        $this->reserve('11:55', '12:25');
    }

    public function test_el_cierre_impide_reprogramar_y_reservar_desde_filament_sin_mover_citas(): void
    {
        $appointment = $this->reserve('09:30', '10:00');
        app(AgendaSettings::class)->fill(['closures' => [['date' => '2030-01-07', 'site_id' => $this->site->id]]])->save();
        $this->assertFalse($this->available('11:00', '11:30'));
        Livewire::test(CreateAppointment::class)->fillForm([
            'patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id,
            'starts_at' => '2030-01-07 11:00', 'ends_at' => '2030-01-07 11:30',
            'status' => 'pending', 'reason' => 'Prueba de cierre',
        ])->call('create')->assertHasFormErrors(['doctor_id']);
        expect(fn () => app(ReprogramarCita::class)->handle($appointment, auth()->id(), new ReprogramarCitaData(
            '11:00', '11:30', 'Cambio de hora',
        )))->toThrow(InvalidArgumentException::class, __('ajustes.agenda.unavailable'));
        $this->assertSame('09:30', $appointment->refresh()->starts_at->format('H:i'));
        $this->assertSame(1, Appointment::query()->where('patient_id', $this->patient->id)->count());
    }

    public function test_reprogramar_relee_la_asignacion_y_rechaza_la_reserva_obsoleta(): void
    {
        $appointment = $this->reserve('09:30', '10:00');
        $other = Doctor::factory()->create(['is_active' => true]);
        $other->sites()->sync([$this->site->id]);
        Appointment::query()->findOrFail($appointment->id)->update(['doctor_id' => $other->id]);

        expect(fn () => app(ReprogramarCita::class)->handle($appointment, auth()->id(), new ReprogramarCitaData(
            '11:00', '11:30', 'Cambio de hora',
        )))->toThrow(InvalidArgumentException::class, __('ajustes.agenda.appointment_changed'));
        $this->assertSame('09:30', $appointment->refresh()->starts_at->format('H:i'));
        $this->assertSame($other->id, $appointment->doctor_id);
        $this->assertDatabaseMissing('appointment_reschedules', ['appointment_id' => $appointment->id]);
    }

    public function test_editar_motivo_respeta_la_reserva_pero_cambiar_a_medico_ausente_se_rechaza(): void
    {
        $appointment = $this->reserve('09:30', '10:00');
        $other = Doctor::factory()->create(['is_active' => true]);
        $other->sites()->sync([$this->site->id]);
        app(AgendaSettings::class)->fill(['closures' => [
            ['date' => '2030-01-07', 'site_id' => $this->site->id, 'doctor_id' => $other->id],
        ]])->save();

        Livewire::test(EditAppointment::class, ['record' => $appointment->getRouteKey()])
            ->fillForm(['doctor_id' => $other->id])->call('save')->assertHasFormErrors(['doctor_id']);
        $this->assertSame($this->doctor->id, $appointment->refresh()->doctor_id);
        app(AgendaSettings::class)->fill(['closures' => [['date' => '2030-01-07']]])->save();
        Livewire::test(EditAppointment::class, ['record' => $appointment->getRouteKey()])
            ->fillForm(['reason' => 'Motivo corregido'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Motivo corregido', $appointment->refresh()->reason);
    }
}
