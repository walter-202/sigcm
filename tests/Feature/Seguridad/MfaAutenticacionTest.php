<?php

declare(strict_types=1);

namespace Tests\Feature\Seguridad;

use App\Actions\Users\RestablecerMfaUsuario;
use App\Filament\Pages\Auth\SetUpMultiFactorAuthenticationPage;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Http\Middleware\EnsureRoleMultiFactorAuthenticationIsEnabled;
use App\Models\AuditEvent;
use App\Models\User;
use App\Settings\SecuritySettings;
use App\Support\Audit\AuditSummary;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class MfaAutenticacionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');

        $this->withMiddleware([EnsureRoleMultiFactorAuthenticationIsEnabled::class]);
    }

    /**
     * @param  callable(): void  $callback
     */
    private function enTransaccion(callable $callback): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $callback();
        } finally {
            $connection->rollBack();
            app(SecuritySettings::class)->refresh();
        }
    }

    private function usuario(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }

    private function appAuthentication(): AppAuthentication
    {
        $provider = Filament::getPanel('admin')->getMultiFactorAuthenticationProviders()['app'] ?? null;

        $this->assertInstanceOf(AppAuthentication::class, $provider);

        return $provider;
    }

    public function test_rol_obligatorio_sin_mfa_es_redirigido_a_configuracion_mfa(): void
    {
        $this->enTransaccion(function (): void {
            $setupUrl = Filament::getSetUpRequiredMultiFactorAuthenticationUrl();
            $this->assertNotNull($setupUrl);

            $admin = $this->usuario('admin@sigcm.local');
            $medico = $this->usuario('medico@sigcm.local');

            $this->actingAs($admin)
                ->get('/admin')
                ->assertRedirect($setupUrl);

            $this->flushSession();
            $this->actingAs($medico)
                ->get('/admin')
                ->assertRedirect($setupUrl);

            $this->actingAs($medico)
                ->get($setupUrl)
                ->assertOk()
                ->assertSee('Aplicación de autenticación');

            $provider = $this->appAuthentication();
            $secret = $provider->generateSecret();
            $medico->saveAppAuthenticationSecret($secret);

            $this->actingAs($medico->refresh())
                ->get('/admin')
                ->assertOk();

            $this->actingAs($medico)
                ->get('/admin/profile')
                ->assertOk()
                ->assertSee('Aplicación de autenticación');
        });
    }

    public function test_recepcion_ingresa_sin_mfa_y_responde_a_cambios_de_security_settings(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = $this->usuario('recepcion@sigcm.local');

            $this->actingAs($recepcion)
                ->get('/admin')
                ->assertOk();

            $this->actingAs($recepcion)
                ->get('/admin/profile')
                ->assertOk()
                ->assertSee('Aplicación de autenticación');

            $settings = app(SecuritySettings::class);
            $settings->mfa_required_roles = ['super_admin', 'medico', 'recepcion'];
            $settings->save();
            $settings->refresh();

            $setupUrl = Filament::getSetUpRequiredMultiFactorAuthenticationUrl();
            $this->assertNotNull($setupUrl);

            $this->actingAs($recepcion)
                ->get('/admin')
                ->assertRedirect($setupUrl);
        });
    }

    public function test_codigo_de_recuperacion_cifrado_funciona_una_sola_vez(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->usuario('medico@sigcm.local');

            $provider = $this->appAuthentication();
            $secret = $provider->generateSecret();
            $codes = $provider->generateRecoveryCodes();

            $provider->saveSecret($medico, $secret);
            $provider->saveRecoveryCodes($medico, $codes);
            $medico->refresh();

            $rawRow = DB::table('users')
                ->where('id', $medico->id)
                ->first(['app_authentication_secret', 'app_authentication_recovery_codes']);

            $this->assertNotNull($rawRow);
            $this->assertIsString($rawRow->app_authentication_secret);
            $this->assertNotSame($secret, $rawRow->app_authentication_secret);
            $this->assertIsString($rawRow->app_authentication_recovery_codes);
            $this->assertStringNotContainsString($codes[0], $rawRow->app_authentication_recovery_codes);

            $this->assertTrue($provider->verifyRecoveryCode($codes[0], $medico));
            $medico->refresh();
            $this->assertCount(count($codes) - 1, $medico->getAppAuthenticationRecoveryCodes() ?? []);

            $this->assertFalse($provider->verifyRecoveryCode($codes[0], $medico));
        });
    }

    public function test_super_admin_reinicia_mfa_de_otro_usuario_con_motivo_auditado_y_otros_roles_no_pueden(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->usuario('admin@sigcm.local');
            $medico = $this->usuario('medico@sigcm.local');
            $recepcion = $this->usuario('recepcion@sigcm.local');

            $provider = $this->appAuthentication();
            $admin->saveAppAuthenticationSecret($provider->generateSecret());
            $medico->saveAppAuthenticationSecret($provider->generateSecret());
            $provider->saveRecoveryCodes($medico, $provider->generateRecoveryCodes());

            $this->assertTrue($medico->refresh()->hasAppAuthenticationEnabled());

            $rechazado = false;

            try {
                app(RestablecerMfaUsuario::class)($medico, $recepcion, 'Intento no autorizado');
            } catch (AuthorizationException) {
                $rechazado = true;
            }

            $this->assertTrue($rechazado);
            $this->assertTrue($medico->refresh()->hasAppAuthenticationEnabled());

            $adminSede = User::query()
                ->whereHas('roles', fn ($query) => $query->where('name', 'admin_sede'))
                ->first();

            if ($adminSede instanceof User) {
                $this->flushSession();
                Livewire::actingAs($adminSede)
                    ->test(ListUsers::class)
                    ->assertTableActionHidden('restablecerMfa', $medico);
            }

            $motivo = 'Cambio de teléfono celular corporativo';

            $this->flushSession();
            Livewire::actingAs($admin->refresh())
                ->test(ListUsers::class)
                ->callTableAction('restablecerMfa', $medico, data: [
                    'reason' => $motivo,
                ])
                ->assertHasNoTableActionErrors()
                ->assertNotified(__('sigcm.users.actions.reset_mfa_ok'));

            $medico->refresh();
            $this->assertFalse($medico->hasAppAuthenticationEnabled());
            $this->assertNull($medico->getAppAuthenticationSecret());
            $this->assertNull($medico->getAppAuthenticationRecoveryCodes());

            $evento = AuditEvent::query()
                ->where('entity_name', 'users')
                ->where('entity_id', $medico->id)
                ->where('actor_user_id', $admin->id)
                ->where('operation', 'UPDATE')
                ->whereRaw("changed_fields->>'action' = ?", ['mfa_reset'])
                ->latest('id')
                ->first();

            $this->assertNotNull($evento);
            $this->assertSame($motivo, $evento->changed_fields['reason'] ?? null);
            $this->assertStringContainsString($motivo, AuditSummary::inline($evento->changed_fields));
        });
    }

    public function test_permite_diferir_mfa_por_sesion_cuando_el_ajuste_esta_activo_y_lo_bloquea_al_desactivarlo(): void
    {
        $this->enTransaccion(function (): void {
            $setupUrl = Filament::getSetUpRequiredMultiFactorAuthenticationUrl();
            $this->assertNotNull($setupUrl);

            $medico = $this->usuario('medico@sigcm.local');

            $this->actingAs($medico)
                ->get($setupUrl)
                ->assertOk()
                ->assertSee(__('ajustes.security.defer_mfa_action'));

            Livewire::actingAs($medico)
                ->test(SetUpMultiFactorAuthenticationPage::class)
                ->assertActionVisible(TestAction::make('deferMfa')->schemaComponent(true, 'content'))
                ->callAction(TestAction::make('deferMfa')->schemaComponent(true, 'content'))
                ->assertNotified(__('ajustes.security.defer_mfa_notice'))
                ->assertRedirect('/admin');

            $this->assertSame($medico->id, session(EnsureRoleMultiFactorAuthenticationIsEnabled::DEFERRED_SESSION_KEY));

            $this->actingAs($medico)
                ->get('/admin')
                ->assertOk();

            $settings = app(SecuritySettings::class);
            $settings->allow_mfa_deferral = false;
            $settings->save();
            $settings->refresh();

            $this->actingAs($medico)
                ->get('/admin')
                ->assertRedirect($setupUrl);

            Livewire::actingAs($medico)
                ->test(SetUpMultiFactorAuthenticationPage::class)
                ->assertDontSee(__('ajustes.security.defer_mfa_action'));
        });
    }
}
