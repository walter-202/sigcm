<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Walter\Cobros\Siat\Support\SiatSector17Validation;

final class SiatValidarSector17Test extends TestCase
{
    public function test_exige_esquema_local_y_rechaza_archivos_no_verificados_sin_contactar_al_sin(): void
    {
        Http::preventStrayRequests();
        $disk = Storage::fake('xsd');
        $disk->put('otro.xsd', '<xs:schema xmlns:xs="http://www.w3.org/2001/XMLSchema"/>');
        $this->artisan('sigcm:siat-validar-sector17')->assertFailed();
        $this->artisan('sigcm:siat-validar-sector17', ['--xsd' => 'https://example.invalid/sector17.xsd'])->assertFailed();
        $this->artisan('sigcm:siat-validar-sector17', ['--xsd' => $disk->path('otro.xsd')])
            ->expectsOutputToContain('XSD')->assertFailed();

        Http::assertNothingSent();
    }

    public function test_muestra_determinista_de_homologacion_y_comprobacion_local(): void
    {
        Http::preventStrayRequests();
        $xml = SiatSector17Validation::fixture();
        $this->assertSame($xml, SiatSector17Validation::fixture());
        $this->assertStringContainsString('<codigoDocumentoSector>17</codigoDocumentoSector>', $xml);

        $path = getenv('SIAT_SECTOR_17_XSD');
        if (is_string($path) && $path !== '') {
            $this->artisan('sigcm:siat-validar-sector17', ['--xsd' => $path])
                ->expectsOutputToContain(hash('sha256', $xml))
                ->expectsOutputToContain(SiatSector17Validation::XSD_SHA256)
                ->expectsOutputToContain('no implica homologación')
                ->assertSuccessful();
        }
        Http::assertNothingSent();
    }
}
