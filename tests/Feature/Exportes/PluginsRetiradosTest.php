<?php

declare(strict_types=1);

namespace Tests\Feature\Exportes;

use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Facades\Filament;
use Tests\TestCase;

class PluginsRetiradosTest extends TestCase
{
    public function test_el_panel_conserva_solo_los_plugins_aprobados(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertTrue($panel->hasPlugin('filament-shield'));
        $this->assertTrue($panel->hasPlugin('guava-calendar'));

        $this->assertFalse($panel->hasPlugin('filament-apex-charts'));
        $this->assertFalse($panel->hasPlugin('pxlrbt/filament-spotlight'));
    }

    public function test_los_paquetes_de_terceros_ya_no_existen_y_export_action_es_nativo(): void
    {
        $this->assertFalse(class_exists('pxlrbt\FilamentExcel\Actions\ExportAction'));
        $this->assertFalse(class_exists('Leandrocfe\FilamentApexCharts\FilamentApexChartsPlugin'));
        $this->assertFalse(class_exists('pxlrbt\FilamentSpotlight\SpotlightPlugin'));

        $this->assertTrue(class_exists(ExportAction::class));
        $this->assertTrue(class_exists(ExportBulkAction::class));
    }

    public function test_composer_ya_no_declara_los_tres_paquetes_ni_el_lock_los_conserva(): void
    {
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);
        $lock = json_decode((string) file_get_contents(base_path('composer.lock')), true, 512, JSON_THROW_ON_ERROR);

        $declaradas = array_keys((array) ($composer['require'] ?? []));

        foreach (['pxlrbt/filament-excel', 'leandrocfe/filament-apex-charts', 'pxlrbt/filament-spotlight'] as $paquete) {
            $this->assertNotContains($paquete, $declaradas);
        }

        $instalados = array_merge(
            array_column((array) ($lock['packages'] ?? []), 'name'),
            array_column((array) ($lock['packages-dev'] ?? []), 'name'),
        );

        foreach (['pxlrbt/filament-excel', 'leandrocfe/filament-apex-charts', 'pxlrbt/filament-spotlight', 'maatwebsite/excel', 'phpoffice/phpspreadsheet', 'wire-elements/spotlight'] as $paquete) {
            $this->assertNotContains($paquete, $instalados);
        }
    }

    public function test_ya_no_quedan_traducciones_de_spotlight(): void
    {
        $this->assertDirectoryDoesNotExist(lang_path('vendor/filament-spotlight'));
        $this->assertDirectoryDoesNotExist(lang_path('vendor/livewire-ui-spotlight'));
    }
}
