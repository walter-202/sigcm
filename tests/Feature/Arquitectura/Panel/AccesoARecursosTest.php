<?php

declare(strict_types=1);

namespace Tests\Feature\Arquitectura\Panel;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Issue #57: cada recurso del panel responde 200 al rol con permiso y 403 al que
 * no lo tiene. Las URLs se mantienen en `/admin/...` (sin prefijo de cluster en
 * esta ola).
 */
class AccesoARecursosTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    /**
     * @param  callable(): void  $test
     */
    private function transactional(callable $test): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $test();
        } finally {
            $connection->rollBack();
        }
    }

    private function userWithRole(string $email, string $role): User
    {
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->syncRoles([$role]);

        return $user->refresh();
    }

    /**
     * Recursos con la URL de listado y quién debe poder abrirlos.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function recursos(): array
    {
        return [
            'citas' => ['/admin/appointments', ['admin@sigcm.local', 'medico@sigcm.local', 'recepcion@sigcm.local']],
            'médicos' => ['/admin/doctors', ['admin@sigcm.local', 'medico@sigcm.local', 'recepcion@sigcm.local']],
            'pacientes' => ['/admin/patients', ['admin@sigcm.local', 'medico@sigcm.local', 'recepcion@sigcm.local']],
            'consultas' => ['/admin/medical-consultations', ['admin@sigcm.local', 'medico@sigcm.local']],
            'historias clínicas' => ['/admin/clinical-records', ['admin@sigcm.local', 'medico@sigcm.local']],
            'auditoría' => ['/admin/audit-events', ['admin@sigcm.local']],
            'usuarios' => ['/admin/users', ['admin@sigcm.local']],
        ];
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function accesos(): iterable
    {
        foreach (self::recursos() as $nombre => [$url, $permitidos]) {
            foreach (['admin@sigcm.local', 'medico@sigcm.local', 'recepcion@sigcm.local'] as $email) {
                yield "{$nombre} · {$email}" => [$url, $email, in_array($email, $permitidos, true)];
            }
        }
    }

    /**
     * @param  string  $url  Ruta del listado.
     * @param  string  $email  Cuenta sembrada.
     * @param  bool  $permitido  Si el rol debería abrir el recurso.
     */
    #[DataProvider('accesos')]
    public function test_el_recurso_responde_segun_el_permiso(string $url, string $email, bool $permitido): void
    {
        $this->transactional(function () use ($url, $email, $permitido): void {
            $role = match ($email) {
                'admin@sigcm.local' => 'super_admin',
                'medico@sigcm.local' => 'medico',
                default => 'recepcion',
            };

            $user = $this->userWithRole($email, $role);
            $this->actingAs($user);

            $response = $this->get($url);

            if ($permitido) {
                $response->assertOk();
            } else {
                $response->assertForbidden();
            }
        });
    }

    public function test_un_usuario_sin_rol_no_entra_a_ningun_recurso(): void
    {
        $this->transactional(function (): void {
            $sinRol = User::factory()->create(['is_active' => true]);
            $sinRol->syncRoles([]);
            $this->actingAs($sinRol);

            foreach (self::recursos() as $nombre => [$url]) {
                $this->get($url)->assertForbidden();
            }
        });
    }
}
