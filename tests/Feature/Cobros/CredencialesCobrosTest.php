<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Models\Site;
use App\Models\User;
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Walter\Cobros\Facades\Cobros;
use Walter\Cobros\Filament\Pages\CobrosCredentials;
use Walter\Cobros\Models\Credential;
use Walter\Cobros\Models\CredentialAudit;
use Walter\Cobros\Support\FakeGateway;

/**
 * Pantalla de credenciales (SIG-COB-50).
 *
 * Criterios: los secretos nunca vuelven al HTML/estado, dejar en blanco conserva
 * el valor, sobrescribir rota y audita, eliminar exige confirmación y recepción /
 * médico no entran.
 */
class CredencialesCobrosTest extends TestCase
{
    private User $admin;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
        $this->site = Site::query()->orderBy('id')->firstOrFail();

        session([CurrentSite::SESSION_KEY => (int) $this->site->getKey()]);

        // La pantalla escribe credenciales y auditoría: cada prueba corre en una
        // transacción para no dejar filas (la auditoría es append-only).
        DB::connection('pgsql')->beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::connection('pgsql')->rollBack();
        DB::purge('pgsql');

        parent::tearDown();
    }

    /**
     * La página solo pinta credenciales; el registro se crea aquí en la base.
     */
    private function crearCredencial(array $payload = ['username' => 'demo', 'password' => 'secreto-viejo']): Credential
    {
        $credential = new Credential([
            'driver' => 'fake',
            'environment' => 'production',
            'payload' => $payload,
            'public_config' => ['base_url' => 'https://sandbox.example.test'],
            'is_active' => true,
        ]);
        $credential->setAttribute('site_id', (int) $this->site->getKey());
        $credential->setAttribute('fingerprint', $credential->computeFingerprint());
        $credential->save();

        return $credential;
    }

    private function pagina(): Testable
    {
        return Livewire::actingAs($this->admin)->test(CobrosCredentials::class);
    }

    public function test_la_pagina_no_expone_el_secreto_en_el_html_ni_en_el_estado(): void
    {
        $this->crearCredencial(['username' => 'demo', 'password' => 'secreto-que-no-debe-salir']);

        $component = $this->pagina()
            ->set('driver', 'fake')
            ->assertOk();

        $html = $component->html();

        $this->assertStringNotContainsString('secreto-que-no-debe-salir', $html);
        $this->assertStringNotContainsString('secreto-que-no-debe-salir', json_encode($component->get('secrets')) ?: '');
        $this->assertStringNotContainsString('secreto-que-no-debe-salir', json_encode($component->get('form')) ?: '');

        // El campo secreto existe, vacío y con el aviso de «dejar en blanco».
        $this->assertNull($component->get('secrets')['password'] ?? null);
        $this->assertStringContainsString('Déjalo en blanco', $html);
    }

    public function test_dejar_los_secretos_en_blanco_conserva_el_valor_guardado(): void
    {
        $this->crearCredencial(['username' => 'demo', 'password' => 'secreto-viejo']);

        $component = $this->pagina()
            ->set('driver', 'fake')
            ->set('values.username', 'demo');

        $component->call('save')->assertHasNoErrors();

        $credential = Credential::query()
            ->withoutGlobalScope('cobros_tenant')
            ->where('driver', 'fake')
            ->where('site_id', $this->site->getKey())
            ->firstOrFail();

        /** @var array<string, mixed> $payload */
        $payload = (array) $credential->getAttribute('payload');

        $this->assertSame('secreto-viejo', $payload['password']);
        // Sin cambios reales en el payload no hay fila de rotación para esta credencial.
        $this->assertSame(
            0,
            CredentialAudit::query()
                ->where('credential_id', $credential->getKey())
                ->where('action', CredentialAudit::ACTION_ROTATED)
                ->count(),
        );
    }

    public function test_escribir_un_secreto_rota_y_deja_auditoria_con_huellas(): void
    {
        $credential = $this->crearCredencial(['username' => 'demo', 'password' => 'secreto-viejo']);
        $previous = (string) $credential->getAttribute('fingerprint');

        $component = $this->pagina()
            ->set('driver', 'fake')
            ->set('secrets.password', 'secreto-nuevo');

        $component->call('save')->assertHasNoErrors();

        $credential->refresh();
        /** @var array<string, mixed> $payload */
        $payload = (array) $credential->getAttribute('payload');

        $this->assertSame('secreto-nuevo', $payload['password']);
        $this->assertNotNull($credential->getAttribute('rotated_at'));

        $audit = CredentialAudit::query()
            ->where('action', CredentialAudit::ACTION_ROTATED)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame($this->admin->getKey(), (int) $audit->getAttribute('actor_id'));
        $this->assertNotSame($previous, $audit->getAttribute('new_fingerprint'));
    }

    public function test_eliminar_la_credencial_deja_auditoria_y_la_quita(): void
    {
        $credential = $this->crearCredencial();

        $component = $this->pagina()->set('driver', 'fake');
        $component->call('mountAction', 'deleteCredential');
        $component->call('callMountedAction');

        $this->assertNull(Credential::query()->withoutGlobalScope('cobros_tenant')->find($credential->getKey()));

        $this->assertSame(
            1,
            CredentialAudit::query()
                ->where('action', CredentialAudit::ACTION_CLEARED)
                ->where('driver', 'fake')
                ->count(),
        );
    }

    public function test_recepcion_y_medico_no_pueden_entrar_a_credenciales(): void
    {
        foreach (['recepcion@sigcm.local', 'medico@sigcm.local'] as $email) {
            $user = User::query()->where('email', $email)->firstOrFail();

            // Filament responde 403 o redirige cuando `canAccess()` es falso; en
            // ningún caso la página (ni sus secretos) llega al usuario.
            $response = $this->actingAs($user)->get('/admin/cobros/credenciales');

            $this->assertContains(
                $response->getStatusCode(),
                [302, 403],
                "El rol de {$email} no debería abrir credenciales.",
            );
            $response->assertDontSee(__('cobros-filament::credentials.title'));
        }
    }

    public function test_probar_conexion_con_http_fake_ok_muestra_mensaje_saneado(): void
    {
        $this->crearCredencial(['username' => 'demo', 'password' => 'clave-buena']);

        $component = $this->pagina()->set('driver', 'fake');

        $component->call('testConnection');

        $this->assertTrue($component->get('testOk'));
        $this->assertStringContainsString('Banco falso disponible', (string) $component->get('testMessage'));
        $this->assertStringNotContainsString('clave-buena', (string) $component->get('testMessage'));
    }

    public function test_probar_conexion_con_fallo_muestra_mensaje_sin_texto_crudo_del_banco(): void
    {
        $this->crearCredencial(['username' => 'demo', 'password' => 'clave-buena']);

        // El driver `fake` falla el healthCheck en su escenario de timeout.
        /** @var FakeGateway $gateway */
        $gateway = Cobros::driver('fake');
        $gateway->willTimeoutOnCreate();

        $component = $this->pagina()->set('driver', 'fake');
        $component->call('testConnection');

        $this->assertFalse($component->get('testOk'));
        $this->assertStringNotContainsString('clave-buena', (string) $component->get('testMessage'));
        $this->assertNotEmpty((string) $component->get('testMessage'));
    }
}
