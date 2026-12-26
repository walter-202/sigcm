<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class BackupCheckTest extends TestCase
{
    public function test_usa_la_fecha_utc_del_nombre_y_lee_el_respaldo_mas_reciente_sin_restaurarlo(): void
    {
        $this->travelTo(now()->parse('2026-12-26 09:00:00 UTC'));
        $disk = Storage::fake('respaldo');
        $disk->put('sigcm-20261220T080000Z.dump', 'anterior');
        $ultimo = 'sigcm-20261225T090000Z.dump';
        $disk->put($ultimo, 'PGDMP-simulado');
        $disk->put('sigcm-20261226T085900Z.dump.partial', 'en curso');
        Process::fake();

        $this->artisan('sigcm:backup-check', ['--directory' => $disk->path('')])
            ->expectsOutputToContain('2026-12-25T09:00:00Z')->assertSuccessful();
        Process::assertRan(static fn (PendingProcess $p): bool => $p->command === ['pg_restore', '--list', $disk->path($ultimo)]);
        $sink = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        Process::assertRan(static fn (PendingProcess $p): bool => $p->command === [
            'pg_restore', '--exit-on-error', '--file='.$sink, $disk->path($ultimo),
        ]);
        Process::assertRanTimes(static fn (): bool => true, 2);
    }

    public function test_rechaza_ausencia_fechas_invalidas_y_copias_antiguas_aunque_se_hayan_recopiado(): void
    {
        $this->travelTo(now()->parse('2026-12-26 09:00:00 UTC'));
        $disk = Storage::fake('respaldo');
        Process::fake();
        $options = ['--directory' => $disk->path('')];
        $this->artisan('sigcm:backup-check')->assertFailed();
        $this->artisan('sigcm:backup-check', $options)->assertFailed();
        $disk->put('sigcm-20261225T085959Z.dump', 'PGDMP');
        $this->artisan('sigcm:backup-check', $options)->expectsOutputToContain('antiguo')->assertFailed();
        $disk->put('sigcm-20261227T000000Z.dump', 'PGDMP');
        $this->artisan('sigcm:backup-check', $options)->expectsOutputToContain('futura')->assertFailed();
        $disk->put('sigcm-20261327T000000Z.dump', 'PGDMP');
        $this->artisan('sigcm:backup-check', $options)->expectsOutputToContain('inválida')->assertFailed();
        Process::assertNothingRan();
    }

    public function test_el_ultimo_archivo_no_puede_ser_un_enlace_y_el_limite_debe_ser_positivo(): void
    {
        $this->travelTo(now()->parse('2026-12-26 09:00:00 UTC'));
        $disk = Storage::fake('respaldo');
        $disk->put('sigcm-20261226T060000Z.dump', 'PGDMP');
        $options = ['--directory' => $disk->path('')];
        Process::fake();
        $this->artisan('sigcm:backup-check', $options + ['--max-age' => 0])->assertFailed();
        $this->artisan('sigcm:backup-check', $options + ['--max-age' => 2])->assertFailed();
        symlink($disk->path('sigcm-20261226T060000Z.dump'), $disk->path('sigcm-20261226T070000Z.dump'));
        $this->artisan('sigcm:backup-check', $options)->assertFailed();
        Process::assertNothingRan();
    }

    public function test_un_catalogo_danado_no_se_oculta_con_la_copia_anterior(): void
    {
        $this->travelTo(now()->parse('2026-12-26 09:00:00 UTC'));
        $disk = Storage::fake('respaldo');
        $disk->put('sigcm-20261226T060000Z.dump', 'PGDMP');
        $disk->put('sigcm-20261226T080000Z.dump', 'PGDMP-truncado');
        Process::fake(['*' => Process::result(errorOutput: 'detalle privado', exitCode: 1)]);

        $this->artisan('sigcm:backup-check', ['--directory' => $disk->path('')])
            ->expectsOutputToContain('catálogo')->doesntExpectOutputToContain('detalle privado')->assertFailed();
    }

    public function test_rechaza_datos_truncados_con_catalogo_legible_sin_exponer_su_contenido(): void
    {
        $this->travelTo(now()->parse('2026-12-26 09:00:00 UTC'));
        $disk = Storage::fake('respaldo');
        $disk->put('sigcm-20261226T080000Z.dump', 'PGDMP-truncado');
        Process::fake(['*' => Process::sequence([
            Process::result(),
            Process::result(errorOutput: 'detalle privado', exitCode: 1),
        ])]);

        $this->artisan('sigcm:backup-check', ['--directory' => $disk->path('')])
            ->expectsOutputToContain('datos del respaldo')
            ->doesntExpectOutputToContain('detalle privado')
            ->assertFailed();
        Process::assertRanTimes(static fn (): bool => true, 2);
    }
}
