<?php

declare(strict_types=1);

namespace Tests\Feature\Seguridad;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ProcesosContenedorTest extends TestCase
{
    public function test_la_web_de_produccion_no_migra_y_el_release_termina_sin_servir_trafico(): void
    {
        $web = $this->runRole('web')->mustRun()->getOutput();
        $this->assertStringContainsString('nginx -g', $web);
        $this->assertStringNotContainsString('artisan migrate', $web);
        $this->assertStringNotContainsString('artisan db:seed', $web);
        $this->assertStringNotContainsString('artisan sigcm:create-admin', $web);

        $release = $this->runRole('release')->mustRun()->getOutput();
        $this->assertSame(1, substr_count($release, 'artisan migrate --force'));
        $this->assertStringContainsString('artisan db:seed --class=RolesAndPermissionsSeeder', $release);
        $this->assertStringNotContainsString('nginx -g', $release);
    }

    public function test_la_web_local_conserva_la_preparacion_y_un_error_de_migracion_detiene_el_release(): void
    {
        $local = $this->runRole('web', ['APP_ENV' => 'local'])->mustRun()->getOutput();
        $this->assertStringContainsString('artisan migrate --force', $local);
        $this->assertStringContainsString('nginx -g', $local);

        $failed = $this->runRole('release', ['FAIL_MIGRATION' => '1']);
        $this->assertSame(2, $failed->run());
        $this->assertStringNotContainsString('artisan db:seed', $failed->getOutput());
    }

    public function test_worker_y_scheduler_no_migran_y_la_reserva_supera_al_timeout(): void
    {
        $worker = $this->runRole('worker')->mustRun()->getOutput();
        $this->assertStringContainsString('artisan queue:work', $worker);
        $this->assertStringNotContainsString('artisan migrate', $worker);
        $this->assertSame(1, preg_match('/--timeout=(\d+)/', $worker, $matches));
        $this->assertGreaterThan((int) $matches[1], config('queue.connections.database.retry_after'));
        $scheduler = $this->runRole('scheduler')->mustRun()->getOutput();
        $this->assertStringContainsString('artisan schedule:work', $scheduler);
        $this->assertStringNotContainsString('artisan migrate', $scheduler);
        $this->assertNotSame(0, $this->runRole('otro')->run());
        $this->assertNotSame(0, $this->runRole('worker', ['DB_QUEUE_RETRY_AFTER' => '90'])->run());
        $this->assertNotSame(0, $this->runRole('worker', ['QUEUE_CONNECTION' => 'sync'])->run());
    }

    public function test_salud_distingue_http_y_los_dos_procesos_de_consola(): void
    {
        $web = $this->runRole('web', [], true)->mustRun()->getOutput();
        $this->assertStringContainsString('http://127.0.0.1:10000/up', $web);
        foreach (['worker' => 'queue:work', 'scheduler' => 'schedule:work'] as $role => $command) {
            $this->assertSame(0, $this->runRole($role, ['PROCESSES' => "php artisan {$command}"], true)->run());
            $this->assertNotSame(0, $this->runRole($role, ['PROCESSES' => 'php artisan migrate'], true)->run());
        }
    }

    /**
     * Ejecuta el script en un directorio aislado, con dobles de los binarios de la imagen.
     *
     * @param  array<string, string>  $env
     */
    private function runRole(string $role, array $env = [], bool $health = false): Process
    {
        $dir = storage_path('framework/testing/container-'.bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn (): bool => File::deleteDirectory($dir));
        $entrypoint = str_replace(
            ['/var/www/html', '/etc/nginx/http.d'],
            [$dir, $dir],
            File::get(base_path('docker/entrypoint.sh')),
        );
        File::put($dir.'/entrypoint.sh', $entrypoint);
        $double = <<<'SH'
            #!/bin/sh
            case "${0##*/}" in
                ps) echo "$PROCESSES" ;;
                php) echo "php $*"
                     if [ "$2" = migrate ] && [ "$FAIL_MIGRATION" = 1 ]; then exit 2; fi ;;
                *) echo "${0##*/} $*" ;;
            esac
            SH;
        foreach (['php', 'php-fpm', 'nginx', 'curl', 'chown', 'sed', 'ps'] as $name) {
            File::put($dir.'/'.$name, $double);
            chmod($dir.'/'.$name, 0700);
        }

        return new Process(['/bin/sh', 'entrypoint.sh', $health ? '--healthcheck' : ''], $dir, $env + [
            'PATH' => $dir.':/usr/bin:/bin',
            'APP_ENV' => 'production',
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'SIGCM_ROLE' => $role,
            'QUEUE_CONNECTION' => 'database',
            'DB_QUEUE_RETRY_AFTER' => '120',
            'PORT' => '10000',
        ]);
    }
}
