<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Doctor;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Demo multisede (#36).
 *
 * Crea «Sede Norte» con un médico y una recepcionista que SOLO operan allí, para
 * poder probar el aislamiento entre sedes. El resto del personal sembrado queda
 * en «Sede Central» (lo hace la migración de sitios).
 *
 * Idempotente. No se registra en producción: es demo/QA.
 */
class DemoMultisedeSeeder extends Seeder
{
    public function run(): void
    {
        $central = Site::query()->where('code', 'CENTRAL')->first();
        $norte = Site::query()->firstOrCreate(
            ['code' => 'NORTE'],
            [
                'name' => 'Sede Norte',
                'address' => 'Av. Norte 123',
                'phone' => '+591 70000000',
                'timezone' => 'America/La_Paz',
                'is_active' => true,
            ],
        );

        $recepcionNorte = User::query()->updateOrCreate(
            ['email' => 'recepcion.norte@sigcm.local'],
            [
                'name' => 'Recepción Sede Norte',
                'password' => Hash::make('RecepcionNorte2026!'),
                'is_active' => true,
                'email_verified_at' => now(),
            ],
        );
        $recepcionNorte->syncRoles(['recepcion']);

        $doctor = Doctor::query()->firstOrCreate(
            ['professional_license' => 'CMP-LP-90001'],
            [
                'first_names' => 'Lucía',
                'last_names' => 'Norteño Vargas',
                'specialty' => 'Medicina general',
                'is_active' => true,
            ],
        );

        $medicoNorte = User::query()->updateOrCreate(
            ['email' => 'medico.norte@sigcm.local'],
            [
                'name' => 'Dra. Lucía Norteño',
                'password' => Hash::make('MedicoNorte2026!'),
                'is_active' => true,
                'email_verified_at' => now(),
            ],
        );
        $medicoNorte->syncRoles(['medico']);

        $doctor->forceFill(['user_id' => $medicoNorte->id])->save();

        // Solo Sede Norte: ni la sede central ni sus citas.
        $recepcionNorte->sites()->sync([$norte->id]);
        $medicoNorte->sites()->sync([$norte->id]);
        $doctor->sites()->sync([$norte->id]);

        if ($central !== null) {
            // El personal de la sede central conserva solo esa sede.
            User::query()
                ->whereIn('email', ['admin@sigcm.local', 'medico@sigcm.local', 'recepcion@sigcm.local'])
                ->get()
                ->each(fn (User $user) => $user->sites()->syncWithoutDetaching([$central->id]));
        }

        $this->command?->info('Sedes demo listas: '.Site::query()->orderBy('id')->pluck('name')->implode(', '));

        DB::table('sites')->where('id', $norte->id)->update(['updated_at' => now()]);
    }
}
