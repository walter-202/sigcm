<?php

declare(strict_types=1);

namespace Tests\Feature\Ajustes;

use App\Models\User;
use App\Providers\Filament\AdminPanelProvider;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RoleLabelsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    public function test_las_etiquetas_de_rol_estan_en_espanol_sin_renombrar_la_base(): void
    {
        $this->assertSame('Médico', AdminPanelProvider::roleLabel('medico'));
        $this->assertSame('Recepción', AdminPanelProvider::roleLabel('recepcion'));
        $this->assertSame('Super administrador', AdminPanelProvider::roleLabel('super_admin'));

        // Un rol sin traducción conserva el formato de Str::headline.
        $this->assertSame('Coordinador General', AdminPanelProvider::roleLabel('coordinador_general'));
    }

    public function test_los_roles_siguen_guardados_con_su_nombre_tecnico(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $this->assertTrue(Role::query()->where('name', 'medico')->where('guard_name', 'web')->exists());
            $this->assertTrue(Role::query()->where('name', 'recepcion')->where('guard_name', 'web')->exists());

            $this->assertSame('medico', User::query()->where('email', 'medico@sigcm.local')->firstOrFail()->getRoleNames()->first());
        } finally {
            $connection->rollBack();
        }
    }
}
