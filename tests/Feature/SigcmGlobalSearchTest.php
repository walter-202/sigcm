<?php

namespace Tests\Feature;

use App\Filament\Resources\Doctors\DoctorResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\Livewire\GlobalSearch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SigcmGlobalSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function roles(): array
    {
        return [
            'super_admin' => ['admin@sigcm.local'],
            'médico' => ['medico@sigcm.local'],
            'recepción' => ['recepcion@sigcm.local'],
        ];
    }

    /**
     * Busca con la caja "Buscar" de la barra superior y devuelve los títulos por categoría.
     *
     * @return Collection<string, Collection<int, string>>
     */
    private function buscarComo(string $email, string $search): Collection
    {
        $this->actingAs(User::query()->where('email', $email)->firstOrFail());

        /** @var GlobalSearchResults $results */
        $results = Livewire::test(GlobalSearch::class)
            ->set('search', $search)
            ->assertOk()
            ->viewData('results');

        return $results->getCategories()
            ->map(fn (iterable $categoryResults): Collection => collect($categoryResults)->map(fn ($result): string => (string) $result->title)->values());
    }

    #[DataProvider('roles')]
    public function test_la_busqueda_global_no_da_500_y_encuentra_medicos_y_pacientes(string $email): void
    {
        $porNombre = $this->buscarComo($email, 'Carlos');
        $this->assertContains('Carlos Alejandro Mendoza Salazar', $porNombre->get(DoctorResource::getPluralModelLabel(), collect())->all());

        $porMatricula = $this->buscarComo($email, 'CMP-LP-40812');
        $this->assertContains('Carlos Alejandro Mendoza Salazar', $porMatricula->get(DoctorResource::getPluralModelLabel(), collect())->all());

        $porCi = $this->buscarComo($email, '6845219');
        $this->assertContains('Rosa María Condori Quispe', $porCi->get(PatientResource::getPluralModelLabel(), collect())->all());

        $sinResultados = $this->buscarComo($email, 'texto-que-no-existe-xyz');
        $this->assertTrue($sinResultados->isEmpty());
    }

    public function test_recepcion_no_ve_usuarios_en_la_busqueda_global_y_super_admin_si(): void
    {
        $this->assertArrayNotHasKey(
            UserResource::getPluralModelLabel(),
            $this->buscarComo('recepcion@sigcm.local', 'sigcm.local')->all(),
        );

        $this->assertNotEmpty(
            $this->buscarComo('admin@sigcm.local', 'recepcion@sigcm.local')->get(UserResource::getPluralModelLabel()),
        );
    }

    public function test_los_atributos_de_busqueda_global_son_columnas_reales(): void
    {
        foreach ([DoctorResource::class, PatientResource::class, UserResource::class] as $resource) {
            $table = $resource::getModel()::query()->getModel()->getTable();
            $columns = DB::connection('pgsql')->getSchemaBuilder()->getColumnListing($table);

            foreach ($resource::getGloballySearchableAttributes() as $attribute) {
                $this->assertContains($attribute, $columns, "{$resource}: '{$attribute}' no es una columna de {$table}.");
            }
        }
    }
}
