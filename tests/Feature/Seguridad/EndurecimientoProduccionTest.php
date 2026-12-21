<?php

declare(strict_types=1);

namespace Tests\Feature\Seguridad;

use App\Filament\Pages\Auth\LoginPage;
use App\Http\Middleware\EnforceSessionIdleTimeout;
use App\Models\AuditEvent;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Pruebas de endurecimiento de producción y seguridad (#47).
 */
class EndurecimientoProduccionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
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
        }
    }

    public function test_cabeceras_de_seguridad_estan_presentes_en_el_panel(): void
    {
        $login = $this->get('/admin/login')->assertOk();
        $login->assertHeader('X-Content-Type-Options', 'nosniff');
        $login->assertHeader('X-Frame-Options', 'DENY');
        $login->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $login->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $this->assertNotEmpty($login->headers->get('Content-Security-Policy'));

        $https = $this->get('https://localhost/admin/login')->assertOk();
        $https->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_sesion_se_cierra_tras_superar_el_tiempo_de_inactividad(): void
    {
        $this->enTransaccion(function (): void {
            config(['session.lifetime' => 30]);

            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();

            $this->actingAs($recepcion)
                ->withSession([
                    EnforceSessionIdleTimeout::LAST_ACTIVITY_SESSION_KEY => now()->subMinutes(31)->timestamp,
                ])
                ->get('/admin')
                ->assertRedirect(Filament::getLoginUrl());

            $this->assertGuest();
        });
    }

    public function test_seis_intentos_fallidos_bloquean_el_login_y_registran_auditoria(): void
    {
        $this->enTransaccion(function (): void {
            $email = 'recepcion@sigcm.local';
            $ip = '127.0.0.1';
            RateLimiter::clear(LoginPage::throttleKey($email, $ip));

            $component = Livewire::test(LoginPage::class);

            // Primeros 5 intentos fallan por credenciales inválidas.
            for ($attempt = 1; $attempt <= LoginPage::MAX_ATTEMPTS; $attempt++) {
                $component
                    ->set('data.email', $email)
                    ->set('data.password', 'ClaveIncorrecta'.$attempt.'!')
                    ->call('authenticate')
                    ->assertHasErrors(['data.email']);
            }

            // El 6.º intento queda bloqueado temporalmente y deja evento en audit_events.
            $component
                ->set('data.email', $email)
                ->set('data.password', 'ClaveIncorrecta6!')
                ->call('authenticate')
                ->assertNotified();

            $evento = AuditEvent::query()
                ->where('entity_name', 'users')
                ->whereRaw("changed_fields->>'action' = ?", ['login_rate_limited'])
                ->whereRaw("changed_fields->>'email' = ?", [$email])
                ->latest('id')
                ->first();

            $this->assertNotNull($evento);
            $this->assertSame($ip, $evento->changed_fields['ip'] ?? null);

            RateLimiter::clear(LoginPage::throttleKey($email, $ip));
        });
    }

    public function test_rol_sigcm_app_opera_dml_y_no_puede_ejecutar_ddl(): void
    {
        $password = (string) env('DB_APP_ROLE_PASSWORD', '');
        $roleExists = (bool) (DB::connection('pgsql')
            ->selectOne("SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'sigcm_app') AS exists_role")
            ->exists_role ?? false);

        if (! $roleExists || $password === '') {
            $this->markTestSkipped('El rol sigcm_app con DB_APP_ROLE_PASSWORD se provisiona en CI y producción (#47).');
        }

        Config::set('database.connections.pgsql_app_test', [
            ...config('database.connections.pgsql'),
            'username' => 'sigcm_app',
            'password' => $password,
        ]);
        DB::purge('pgsql_app_test');

        $appConn = DB::connection('pgsql_app_test');
        $appConn->beginTransaction();

        try {
            // DML permitido: lectura de pacientes y escritura en audit_events.
            $count = (int) $appConn->table('patients')->count();
            $this->assertGreaterThan(0, $count);

            $id = $appConn->table('audit_events')->insertGetId([
                'actor_user_id' => null,
                'entity_name' => 'users',
                'entity_id' => 0,
                'operation' => 'UPDATE',
                'changed_fields' => json_encode(['action' => 'sigcm_app_dml_check']),
                'occurred_at' => now(),
            ]);
            $this->assertGreaterThan(0, $id);

            // DDL denegado: CREATE TABLE debe fallar con SQLSTATE 42501.
            $ddlCode = null;
            try {
                $appConn->statement('CREATE TABLE prueba_ddl_no_permitida (id INT)');
            } catch (QueryException $exception) {
                $ddlCode = (string) $exception->getCode();
            }

            $this->assertSame('42501', $ddlCode);
        } finally {
            $appConn->rollBack();
            DB::purge('pgsql_app_test');
        }
    }
}
