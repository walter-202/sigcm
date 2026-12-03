<?php

declare(strict_types=1);

namespace Tests\Feature\CalendarioMovil;

use App\Filament\Widgets\AgendaCalendarWidget;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * La agenda debe ser usable en pantallas angostas (390 px): el calendario abre
 * en una vista que cabe (día) y ofrece un control para pasar a lista o volver a
 * la semana. En escritorio la vista inicial sigue siendo la semana.
 *
 * Las opciones se verifican sobre el widget real; el ancho del viewport lo
 * resuelve el control responsive de la vista Blade.
 */
class AgendaResponsiveTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
    }

    public function test_el_calendario_abre_en_la_semana_en_escritorio(): void
    {
        $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $this->actingAs($recepcion);

        $widget = Livewire::test(AgendaCalendarWidget::class)->assertOk();

        $this->assertSame('timeGridWeek', $widget->instance()->getCalendarView()->value);
        $this->assertSame('Semana', $widget->instance()->getOptions()['buttonText']['timeGridWeek']);
    }

    public function test_la_barra_de_herramientas_mantiene_las_vistas_y_textos_en_espanol(): void
    {
        $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $this->actingAs($recepcion);

        $options = Livewire::test(AgendaCalendarWidget::class)->instance()->getOptions();

        // La barra ofrece todas las vistas; en móvil "Mes" y "Semana" se ocultan por CSS.
        $this->assertSame('dayGridMonth,timeGridWeek,timeGridDay,listWeek today prev,next', $options['headerToolbar']['end']);

        $this->assertSame('Día', $options['buttonText']['timeGridDay']);
        $this->assertSame('Lista', $options['buttonText']['listWeek']);
        $this->assertSame('Hoy', $options['buttonText']['today']);
    }

    public function test_la_agenda_expone_la_vista_movil_y_mantiene_las_acciones_del_menu(): void
    {
        $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $this->actingAs($recepcion);

        $widget = Livewire::test(AgendaCalendarWidget::class)->assertOk();

        // El control responsive arranca en la vista de día y no toca el menú de acciones.
        $this->assertNotNull($widget->instance()->getEventClickContextMenuActions());

        $html = $widget->html();
        $this->assertStringContainsString('sigcmAgendaResponsive', $html);
        $this->assertStringContainsString('timeGridDay', $html);
    }
}
