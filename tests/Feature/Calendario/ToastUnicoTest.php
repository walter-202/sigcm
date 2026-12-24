<?php

declare(strict_types=1);

namespace Tests\Feature\Calendario;

use App\Filament\Widgets\AgendaCalendarWidget;
use App\Models\User;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Calendario\Concerns\InteractsWithAgendaCalendar;
use Tests\TestCase;

class ToastUnicoTest extends TestCase
{
    use InteractsWithAgendaCalendar;

    public function test_crear_desde_el_calendario_avisa_una_sola_vez(): void
    {
        $this->travelTo(Carbon::parse('2026-12-21 08:00:00', 'America/La_Paz'));

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        $this->actingAs(User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail());

        $c = DB::connection('pgsql');
        $c->beginTransaction();
        try {
            Livewire::test(AgendaCalendarWidget::class)
                ->callAction('createAppointment', data: [
                    'patient_id' => 2, 'doctor_id' => 1, 'site_id' => 1,
                    'starts_at' => '2026-12-22 15:00:00', 'ends_at' => '2026-12-22 15:30:00',
                    'status' => 'pending', 'reason' => 'Toast único QA',
                ]);

            $mailbox = app(NotificationMailbox::class);
            $mailbox->flush();
            $all = $mailbox->pull();

            $this->assertCount(1, $all);
            $this->assertSame(__('sigcm.schedule.created_ok'), Notification::fromArray($all[0])->getTitle());
        } finally {
            $c->rollBack();
        }
    }
}
