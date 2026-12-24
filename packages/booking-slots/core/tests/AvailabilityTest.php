<?php

declare(strict_types=1);

namespace BookingSlots\Core\Tests;

use BookingSlots\Core\Data\AvailabilityQuery;
use BookingSlots\Core\Data\ScheduleException;
use BookingSlots\Core\Data\ScheduleRule;
use BookingSlots\Core\Enums\ExceptionKind;
use BookingSlots\Core\Enums\ExceptionScope;
use BookingSlots\Core\Enums\SlotStatus;
use BookingSlots\Core\Services\AvailabilityEngine;
use BookingSlots\Core\Services\SlotFinder;
use BookingSlots\Core\Testing\FrozenClock;
use BookingSlots\Core\Testing\InMemoryHolidayProvider;
use BookingSlots\Core\Testing\InMemoryOccupancyProvider;
use BookingSlots\Core\Testing\InMemoryScheduleProvider;
use BookingSlots\Core\ValueObjects\TimeRange;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class AvailabilityTest extends TestCase
{
    public function test_la_grilla_respeta_horario_local_anticipacion_feriados_y_ocupacion(): void
    {
        $date = '2026-12-28';
        $tz = 'America/La_Paz';
        $query = new AvailabilityQuery(7, 1, $date, 30, $tz, 10);
        $finder = new SlotFinder(
            new InMemoryScheduleProvider([new ScheduleRule(7, 1, 1, '09:00', '11:00')]),
            new InMemoryHolidayProvider([
                new ScheduleException(ExceptionScope::Scope, ExceptionKind::Closed, $date, scopeId: 2),
                new ScheduleException(ExceptionScope::Resource, ExceptionKind::Closed, $date, resourceId: 7, startTime: '10:00', endTime: '10:30'),
            ]),
            new InMemoryOccupancyProvider([7 => [6 => TimeRange::fromLocal($date, '09:40', '10:00', $tz)]]),
            new FrozenClock(CarbonImmutable::parse('2026-12-28 12:55:00 UTC')),
        );

        self::assertSame([SlotStatus::Past, SlotStatus::Full, SlotStatus::Available], array_column($finder->slots($query), 'status'));
        self::assertSame('2026-12-28T14:30:00Z', $finder->available($query)[0]->key());
        self::assertCount(2, $finder->available($query, ignoreBookingId: 6));
        self::assertSame([], $finder->slots($query->forDate('2026-12-29')));
    }

    public function test_horario_exacto_no_redondea_y_admite_turnos_contiguos(): void
    {
        $start = CarbonImmutable::parse('2026-12-28 10:10:00 UTC');
        $range = new TimeRange($start, $start->addMinutes(30));
        $engine = new AvailabilityEngine;
        $busy = [new TimeRange($start->subMinutes(20), $start), new TimeRange($range->end, $range->end->addHour())];
        self::assertTrue($engine->assess($range, $busy, $start)->isBookable());
        $busy[] = new TimeRange($start->subMinute(), $start->addSecond());
        self::assertFalse($engine->assess($range, $busy, $start)->isBookable());
        self::assertSame(1, $engine->assess($range, $busy, $start, 2)->remaining());
    }
}
