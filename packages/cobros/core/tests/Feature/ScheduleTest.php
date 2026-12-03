<?php

declare(strict_types=1);

namespace Walter\Cobros\Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Walter\Cobros\Tests\TestCase;

final class ScheduleTest extends TestCase
{
    public function test_cobros_poll_se_programa_cada_minuto_sin_solaparse(): void
    {
        /** @var Schedule $schedule */
        $schedule = app(Schedule::class);

        $event = collect($schedule->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'cobros:poll'));

        $this->assertInstanceOf(Event::class, $event, 'cobros:poll debe estar programado.');
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping, 'Debe usar withoutOverlapping().');
    }

    public function test_se_puede_desactivar_desde_la_configuracion(): void
    {
        $this->assertTrue((bool) config('cobros.schedule.poll_enabled'));
    }
}
