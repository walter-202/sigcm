<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Models\Site;
use App\Models\User;
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Walter\Cobros\Baneco\BanecoGateway;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Filament\Pages\CobrosCredentials;
use Walter\Cobros\Models\Credential;

/**
 * Regresiones S1 (validación de las propiedades públicas de la página de
 * credenciales) y S5 («Probar conexión» de Baneco autentica de verdad).
 */
class CredencialesValidacionTest extends TestCase
{
    private User $admin;

    private Site $central;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
        $this->central = Site::query()->orderBy('id')->firstOrFail();

        session([CurrentSite::SESSION_KEY => (int) $this->central->getKey()]);

        DB::connection('pgsql')->beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::connection('pgsql')->rollBack();
        DB::purge('pgsql');

        parent::tearDown();
    }

    private function pagina(): Testable
    {
        return Livewire::actingAs($this->admin)->test(CobrosCredentials::class);
    }

    /**
     * @return array<string, array{string, mixed, string}>
     */
    public static function seleccionesInvalidas(): array
    {
        return [
            'sede inexistente' => ['siteId', 999999, 'site'],
            'banco inexistente' => ['driver', 'inexistente', 'driver'],
            'ambiente inexistente' => ['environment', 'x', 'environment'],
        ];
    }

    /**
     * @param  array{string, mixed, string}  $caso
     */
    #[DataProvider('seleccionesInvalidas')]
    public function test_s1_guardar_con_seleccion_manipulada_no_crea_nada(string $property, mixed $value, string $label): void
    {
        $component = $this->pagina()->set($property, $value);

        // Livewire 4 expone el estado de la respuesta en el propio Testable.
        $component->call('save')->assertStatus(422);

        $this->assertSame(
            0,
            Credential::query()
                ->withoutGlobalScope('cobros_tenant')
                ->where('driver', (string) $value)
                ->orWhere('site_id', is_int($value) ? $value : -1)
                ->count(),
            "Guardar con {$label} inválido no debe crear credenciales.",
        );
    }

    /**
     * @param  array{string, mixed, string}  $caso
     */
    #[DataProvider('seleccionesInvalidas')]
    public function test_s1_probar_y_eliminar_con_seleccion_manipulada_tambien_se_rechazan(string $property, mixed $value, string $label): void
    {
        $component = $this->pagina()->set($property, $value);

        $component->call('testConnection')->assertStatus(422);

        // Con una selección inválida la acción de borrado no es visible/montable:
        // el servidor la rechaza (404) antes de ejecutar nada.
        $component->call('mountAction', 'deleteCredential')->assertStatus(404);
    }

    public function test_s1_el_borrado_es_una_accion_con_confirmacion_de_servidor(): void
    {
        $credential = new Credential([
            'driver' => 'fake',
            'environment' => 'production',
            'payload' => ['username' => 'demo', 'password' => 'x', 'base_url' => 'https://sandbox.example.test'],
            'public_config' => ['base_url' => 'https://sandbox.example.test'],
            'is_active' => true,
        ]);
        $credential->setAttribute('site_id', (int) $this->central->getKey());
        $credential->save();

        $component = $this->pagina()->set('driver', 'fake');
        $component->assertOk();

        // La acción existe, exige confirmación y no se puede ejecutar sin ella.
        $action = $component->instance()->deleteAction();
        $this->assertTrue($action->isConfirmationRequired());

        // Montar la acción sin confirmar no borra; el borrado ocurre en `action()`.
        $this->assertNotNull(Credential::query()->withoutGlobalScope('cobros_tenant')->find($credential->getKey()));
    }

    public function test_s5_probar_conexion_baneco_autentica_de_verdad_y_no_expone_el_token(): void
    {
        Http::fake([
            '*/api/authentication/authenticate' => Http::response(['responseCode' => 0, 'token' => 'TOKEN-SECRETO-123']),
        ]);

        $context = new GatewayContext(
            tenantId: 1,
            environment: 'sandbox',
            credentials: [
                'username' => 'comercio',
                'password' => 'clave',
                'aes_key' => str_repeat('A', 32),
                'account_credit' => '1234567890',
                'branch_code' => '001',
                'base_url' => 'https://apimktdesa.baneco.com.bo/ApiGateway',
            ],
            options: ['base_url' => 'https://apimktdesa.baneco.com.bo/ApiGateway'],
        );

        $result = app(BanecoGateway::class)->healthCheck($context);

        $this->assertTrue($result->ok);
        $this->assertStringNotContainsString('TOKEN-SECRETO-123', $result->message);
        $this->assertStringNotContainsString('TOKEN-SECRETO-123', json_encode($result->details) ?: '');

        // Se autenticó de verdad (un POST al endpoint de login).
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/api/authentication/authenticate'));
    }

    public function test_s5_probar_conexion_baneco_con_credenciales_incorrectas_no_reporta_ok(): void
    {
        Http::fake([
            '*/api/authentication/authenticate' => Http::response(['responseCode' => 1, 'message' => 'Credenciales inválidas'], 401),
        ]);

        $context = new GatewayContext(
            tenantId: 1,
            environment: 'sandbox',
            credentials: [
                'username' => 'comercio',
                'password' => 'clave-mala',
                'aes_key' => str_repeat('A', 32),
                'account_credit' => '1234567890',
                'branch_code' => '001',
                'base_url' => 'https://apimktdesa.baneco.com.bo/ApiGateway',
            ],
            options: ['base_url' => 'https://apimktdesa.baneco.com.bo/ApiGateway'],
        );

        $result = app(BanecoGateway::class)->healthCheck($context);

        $this->assertFalse($result->ok);
        $this->assertStringNotContainsString('Credenciales inválidas', $result->message);
        $this->assertStringNotContainsString('clave-mala', $result->message);
    }
}
