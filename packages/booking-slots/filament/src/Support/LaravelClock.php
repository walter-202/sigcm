<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Psr\Clock\ClockInterface;

/** Reloj PSR-20 sobre el de Laravel: respeta Carbon::setTestNow() / $this->travelTo() en pruebas. */
final class LaravelClock implements ClockInterface
{
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::instance(Date::now());
    }
}
