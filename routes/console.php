<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Cierra las citas que quedaron abiertas más allá de la tolerancia configurada.
Schedule::command('sigcm:cerrar-citas-vencidas')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Avisa a los médicos sobre borradores clínicos sin firmar con más de 24 horas (#29).
Schedule::command('sigcm:notificar-borradores-sin-firmar')
    ->hourly()
    ->withoutOverlapping();
