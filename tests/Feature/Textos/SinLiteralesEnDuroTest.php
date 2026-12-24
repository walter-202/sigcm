<?php

declare(strict_types=1);

namespace Tests\Feature\Textos;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Guardia contra textos visibles en duro.
 *
 * Recorre los componentes de interfaz del carril Textos (Schemas, Tables,
 * RelationManagers y Pages de Resources, más el tablero) y falla si vuelve a
 * aparecer una etiqueta, marcador, título, aviso o descripción con cadena
 * literal. Las exclusiones son rutas de otros carriles y se listan abajo.
 */
class SinLiteralesEnDuroTest extends TestCase
{
    /**
     * Componentes cuyo texto visible debe venir de `lang/`.
     *
     * @var list<string>
     */
    private const array METHODS = [
        'label',
        'placeholder',
        'heading',
        'title',
        'modalHeading',
        'helperText',
        'description',
        'modalDescription',
    ];

    /**
     * Valores no textuales permitidos (guiones de marcador de posición).
     *
     * @var list<string>
     */
    private const array ALLOWED_LITERALS = ['-', '—'];

    /**
     * Archivos de otros carriles dentro de las mismas carpetas.
     *
     * @var list<string>
     */
    private const array EXCLUDED_PATHS = [
        'app/Filament/Resources/Appointments/Schemas/',
        'app/Filament/Resources/Appointments/Tables/',
        'app/Filament/Resources/Appointments/Pages/',
        'app/Filament/Resources/Patients/Tables/PatientsTable.php',
        'app/Filament/Resources/Patients/RelationManagers/AppointmentsRelationManager.php',
        'app/Filament/Resources/AuditEvents/Tables/AuditEventsTable.php',
        'app/Filament/Widgets/AgendaCalendarWidget.php',
        'app/Filament/Widgets/AppointmentsByStatusChartWidget.php',
        'app/Filament/Widgets/ClinicalActivityByDoctorChartWidget.php',
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function archivosDeInterfaz(): array
    {
        return [
            'schemas' => ['app/Filament/Resources/*/Schemas'],
            'tables' => ['app/Filament/Resources/*/Tables'],
            'relation managers' => ['app/Filament/Resources/*/RelationManagers'],
            'pages' => ['app/Filament/Resources/*/Pages'],
            'dashboard' => ['app/Filament/Widgets'],
        ];
    }

    #[DataProvider('archivosDeInterfaz')]
    public function test_no_hay_textos_visibles_en_duro(string $pattern): void
    {
        $archivos = glob(base_path($pattern.'/*.php')) ?: [];

        $this->assertNotEmpty($archivos, "El patrón {$pattern} no encontró archivos.");

        $infracciones = [];

        $basePath = str_replace('\\', '/', base_path()).'/';

        foreach ($archivos as $archivo) {
            $relativa = str_replace($basePath, '', str_replace('\\', '/', $archivo));

            if ($this->estaExcluido($relativa)) {
                continue;
            }

            foreach ($this->literales($archivo) as $linea => $texto) {
                $infracciones[] = "{$relativa}:{$linea} → «{$texto}»";
            }
        }

        $this->assertSame(
            [],
            $infracciones,
            "Hay textos visibles en duro; muévelos a lang/es/sigcm.php:\n".implode("\n", $infracciones),
        );
    }

    private function estaExcluido(string $ruta): bool
    {
        foreach (self::EXCLUDED_PATHS as $excluida) {
            if (str_ends_with($excluida, '/') ? str_starts_with($ruta, $excluida) : $ruta === $excluida) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function literales(string $archivo): array
    {
        $metodos = implode('|', array_map(static fn (string $metodo): string => preg_quote($metodo, '/'), self::METHODS));
        $patron = '/->(?:'.$metodos.')\s*\(\s*\'([^\']*)\'\s*[,)]/u';

        $encontrados = [];

        foreach (file($archivo, FILE_IGNORE_NEW_LINES) ?: [] as $indice => $linea) {
            $recortada = ltrim($linea);

            if (str_starts_with($recortada, '*') || str_starts_with($recortada, '//') || str_starts_with($recortada, 'use ')) {
                continue;
            }

            if (preg_match_all($patron, $linea, $coincidencias) === 0) {
                continue;
            }

            foreach ($coincidencias[1] as $texto) {
                if (in_array(trim($texto), self::ALLOWED_LITERALS, true)) {
                    continue;
                }

                $encontrados[$indice + 1] = $texto;
            }
        }

        return $encontrados;
    }
}
