<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Walter\Cobros\Siat\Exceptions\SiatException;
use Walter\Cobros\Siat\Support\SiatSector17Validation;

final class SiatValidarSector17 extends Command
{
    protected $signature = 'sigcm:siat-validar-sector17 {--xsd= : Ruta al XSD local de Hospitales y Clínicas del SIN}';

    protected $description = 'Valida una factura computarizada ficticia del sector 17 sin envío ni credenciales';

    public function handle(): int
    {
        $path = $this->option('xsd');
        if (! is_string($path) || $path === '' || str_contains($path, '://') || ! is_file($path) || ! is_readable($path)) {
            $this->error('Indica el XSD local del SIN mediante --xsd. Consulta el README de packages/cobros/siat.');

            return self::FAILURE;
        }

        $xsd = file_get_contents($path, length: 1024 * 1024);
        if ($xsd === false || hash('sha256', $xsd) !== SiatSector17Validation::XSD_SHA256) {
            $this->error('El XSD no coincide con la revisión verificada. Revisa su procedencia y versión.');

            return self::FAILURE;
        }

        try {
            $xml = SiatSector17Validation::fixture();
            SiatSector17Validation::validate($xml, $xsd);
        } catch (SiatException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line('XSD SHA-256  '.SiatSector17Validation::XSD_SHA256);
        $this->line('XML SHA-256  '.hash('sha256', $xml));
        $this->info('Sector 17 válido para este XSD. La validación local no implica homologación ante el SIN.');

        return self::SUCCESS;
    }
}
