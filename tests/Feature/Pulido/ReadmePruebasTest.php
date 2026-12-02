<?php

declare(strict_types=1);

namespace Tests\Feature\Pulido;

use Tests\TestCase;

/**
 * El README debe explicar cómo preparar la base de pruebas y correr pruebas
 * filtradas, además de cómo crear el administrador inicial, sin contraseñas
 * literales.
 */
class ReadmePruebasTest extends TestCase
{
    public function test_el_readme_documenta_la_seccion_de_pruebas(): void
    {
        $readme = (string) file_get_contents(base_path('README.md'));

        $this->assertMatchesRegularExpression('/^## Pruebas$/m', $readme);
        $this->assertStringContainsString('_test', $readme);
        $this->assertStringContainsString('db_sigcm_test', $readme);
        $this->assertStringContainsString('createdb db_sigcm_test', $readme);
        $this->assertStringContainsString('--filter=', $readme);
        $this->assertStringContainsString('sigcm:create-admin', $readme);
        $this->assertStringContainsString('ADMIN_PASSWORD', $readme);
    }

    public function test_el_readme_no_expone_contrasenas_literales(): void
    {
        $readme = (string) file_get_contents(base_path('README.md'));

        $this->assertDoesNotMatchRegularExpression('/\b(Admin|Medico|Recepcion)20\d{2}!/', $readme);
        // Se aceptan marcadores (…, $VAR) pero no un valor asignado literal.
        $this->assertDoesNotMatchRegularExpression('/DB_PASSWORD=[^\s`…$]/', $readme);
        $this->assertDoesNotMatchRegularExpression('/--password=[^\s`…$]/', $readme);
    }
}
