<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Filament\Resources\Services\Pages\EditService;
use App\Filament\Resources\Services\RelationManagers\PricesRelationManager;
use App\Filament\Resources\Services\ServiceResource;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use App\Models\User;
use App\Policies\ServicePricePolicy;
use App\Support\Users\UserAssignmentGuard;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * R2 · El administrador de sede no toca precios de otra sede ni el precio base.
 *
 * QA creó `service 2 @ Central = Bs 999` desde Norte: el selector mostraba todas
 * las sedes y el servidor no comprobaba nada. El catálogo de servicios es global
 * (nombre, duración, estado) y solo la administración general lo edita.
 */
class PreciosAdminSedeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');
        Filament::setCurrentPanel('admin');
    }

    /**
     * @param  callable(): void  $test
     */
    private function enTransaccion(callable $test): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $test();
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @return array{central: Site, norte: Site}
     */
    private function sedes(): array
    {
        $central = Site::query()->orderBy('id')->firstOrFail();
        $norte = Site::query()->whereKeyNot($central->id)->firstOrFail();

        return ['central' => $central, 'norte' => $norte];
    }

    private function adminDeNorte(): User
    {
        $sedes = $this->sedes();

        /** @var User $user */
        $user = User::query()->where('email', 'admin.norte.qa@sigcm.local')->first()
            ?? User::query()->where('email', 'admin@sigcm.local')->firstOrFail();

        $user->forceFill(['is_active' => true])->save();
        $user->syncRoles([RolesAndPermissionsSeeder::ADMIN_SEDE_ROLE]);
        $user->sites()->sync([$sedes['norte']->id]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }

    public function test_el_administrador_de_sede_solo_ve_precios_de_su_sede(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->adminDeNorte();

            $service = Service::factory()->create();
            $precioNorte = ServicePrice::factory()->for($service)->price('180.00')->create(['site_id' => $sedes['norte']->id]);
            $precioCentral = ServicePrice::factory()->for($service)->price('100.00')->create(['site_id' => $sedes['central']->id]);
            $precioBase = ServicePrice::factory()->for($service)->price('90.00')->create(['site_id' => null]);

            $this->actingAs($admin);

            Livewire::test(PricesRelationManager::class, [
                'ownerRecord' => $service,
                'pageClass' => EditService::class,
            ])
                ->assertOk()
                ->assertCanSeeTableRecords([$precioNorte])
                ->assertCanNotSeeTableRecords([$precioCentral, $precioBase]);
        });
    }

    public function test_el_administrador_de_sede_no_crea_un_precio_en_otra_sede(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->adminDeNorte();
            $service = Service::factory()->create();

            $this->actingAs($admin);

            $this->expectException(InvalidArgumentException::class);

            // Servidor: aunque el payload traiga Central, se rechaza.
            UserAssignmentGuard::assertSiteAssignable($admin, $sedes['central']->id);

            $this->assertFalse(
                ServicePrice::query()->where('service_id', $service->id)->where('site_id', $sedes['central']->id)->exists(),
            );
        });
    }

    public function test_el_administrador_de_sede_no_crea_el_precio_base(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->adminDeNorte();

            $this->expectException(InvalidArgumentException::class);

            UserAssignmentGuard::assertSiteAssignable($admin, null);
        });
    }

    public function test_el_administrador_de_sede_si_crea_un_precio_en_su_sede(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->adminDeNorte();
            $service = Service::factory()->create();

            $this->actingAs($admin);

            Livewire::test(PricesRelationManager::class, [
                'ownerRecord' => $service,
                'pageClass' => EditService::class,
            ])
                ->callTableAction('create', data: [
                    'site_id' => $sedes['norte']->id,
                    'price' => '180.00',
                    'valid_from' => now()->toDateString(),
                ])
                ->assertHasNoTableActionErrors();

            $this->assertTrue(
                ServicePrice::query()
                    ->where('service_id', $service->id)
                    ->where('site_id', $sedes['norte']->id)
                    ->where('price', '180.00')
                    ->exists(),
                'El precio de su sede debe crearse.',
            );
        });
    }

    public function test_la_policy_rechaza_precio_de_otra_sede_aunque_se_envie_el_payload(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $admin = $this->adminDeNorte();
            $service = Service::factory()->create();

            $precioCentral = ServicePrice::factory()->for($service)->create(['site_id' => $sedes['central']->id]);

            $policy = new ServicePricePolicy;

            $this->assertFalse($policy->view($admin, $precioCentral));
            $this->assertFalse($policy->update($admin, $precioCentral));
            $this->assertFalse($policy->delete($admin, $precioCentral));
        });
    }

    public function test_el_administrador_de_sede_no_edita_el_servicio_global(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->adminDeNorte();
            $service = Service::factory()->create();

            $this->actingAs($admin);

            $this->assertFalse(
                ServiceResource::canEdit($service),
                'El nombre, la duración y el estado del servicio son del catálogo global.',
            );
            $this->assertFalse(
                ServiceResource::canCreate(),
                'Solo la administración general crea servicios.',
            );
        });
    }
}
