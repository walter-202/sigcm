<?php

declare(strict_types=1);

namespace Tests\Feature\Exportes;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\Livewire\GlobalSearch;
use Livewire\Livewire;
use Tests\TestCase;

class GlobalSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    public function test_la_busqueda_global_nativa_responde_200_y_encuentra_pacientes(): void
    {
        $this->actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail());

        /** @var GlobalSearchResults $results */
        $results = Livewire::test(GlobalSearch::class)
            ->set('search', 'Rosa')
            ->assertOk()
            ->viewData('results');

        $this->assertNotEmpty($results->getCategories());
    }

    public function test_el_panel_declara_los_atajos_de_busqueda_global_y_las_notificaciones_en_base(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertSame(['command+k', 'ctrl+k'], $panel->getGlobalSearchKeyBindings());
        $this->assertTrue($panel->hasDatabaseNotifications());
    }
}
