<?php

declare(strict_types=1);

namespace App\Console\Commands;

use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;

final class BackupCheck extends Command
{
    protected $signature = 'sigcm:backup-check
        {--directory= : Directorio privado con copias finalizadas de SIGCM}
        {--max-age=24 : Antigüedad máxima en horas}';

    protected $description = 'Comprueba antigüedad, catálogo y lectura de datos del último respaldo lógico sin restaurarlo';

    public function handle(): int
    {
        $hours = filter_var($this->option('max-age'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $directory = $this->option('directory');
        if ($hours === false || ! is_string($directory) || $directory === '' || ! is_dir($directory) || ! is_readable($directory)) {
            return $this->failCheck('Indica un directorio legible y un máximo de horas positivo.');
        }

        $latest = null;
        try {
            foreach (new FilesystemIterator($directory) as $file) {
                if (preg_match('/^sigcm-[0-9]{8}T[0-9]{6}Z\.dump$/D', $file->getFilename())
                    && ($latest === null || $file->getFilename() > $latest->getFilename())) {
                    $latest = $file;
                }
            }
        } catch (RuntimeException) {
            return $this->failCheck('No se pudo revisar el directorio de respaldos.');
        }

        if ($latest === null || $latest->isLink() || ! $latest->isFile() || ! $latest->isReadable() || $latest->getRealPath() === false) {
            return $this->failCheck('No se encontró un respaldo regular y legible.');
        }

        // La fecha de modificación cambia al copiar o mover el archivo entre equipos.
        $stamp = substr($latest->getFilename(), 6, 16);
        $format = 'Ymd\THis\Z';
        $date = DateTimeImmutable::createFromFormat('!'.$format, $stamp, new DateTimeZone('UTC'));
        if (! $date || $date->format($format) !== $stamp) {
            return $this->failCheck('El último respaldo tiene una fecha inválida.');
        }
        $seconds = now()->getTimestamp() - $date->getTimestamp();
        if ($seconds < 0) {
            return $this->failCheck('El último respaldo tiene una fecha futura.');
        }
        if ($seconds > $hours * 3600) {
            return $this->failCheck('El último respaldo es demasiado antiguo.', $seconds);
        }

        try {
            // La lista de objetos puede seguir intacta aunque falten bloques de datos.
            $valid = Process::quietly()->timeout(30)->run(['pg_restore', '--list', $latest->getRealPath()])->successful();
        } catch (RuntimeException) {
            $valid = false;
        }
        if (! $valid) {
            return $this->failCheck('No se pudo leer el catálogo del respaldo con pg_restore.', $seconds);
        }

        // Generar el script hacia el dispositivo nulo obliga a leer y
        // descomprimir los datos. No ejecutar SQL ni guardar su contenido.
        $sink = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        try {
            $readable = Process::quietly()->timeout(120)->run([
                'pg_restore', '--exit-on-error', '--file='.$sink, $latest->getRealPath(),
            ])->successful();
        } catch (RuntimeException) {
            $readable = false;
        }
        if (! $readable) {
            return $this->failCheck('No se pudieron leer los datos del respaldo con pg_restore.', $seconds);
        }

        $utc = $date->format('Y-m-d\TH:i:s\Z');
        Log::info('sigcm.backup-check', ['ok' => true, 'fecha_utc' => $utc, 'antiguedad_segundos' => $seconds]);
        $this->info("Catálogo y datos legibles del respaldo de {$utc}. Falta comprobar la restauración por separado.");

        return self::SUCCESS;
    }

    private function failCheck(string $message, ?int $seconds = null): int
    {
        Log::warning('sigcm.backup-check', ['ok' => false, 'motivo' => $message, 'antiguedad_segundos' => $seconds]);
        $this->error($message);

        return self::FAILURE;
    }
}
