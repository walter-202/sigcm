<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * Los roles y permisos se siembran siempre; las cuentas y citas demo solo en local y testing.
     */
    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);

        if (app()->environment('local', 'testing')) {
            $this->seedDemoData();
        }
    }

    /**
     * Cuentas demo (admin, médico, recepción) y citas demo. Nunca debe correr en producción.
     */
    private function seedDemoData(): void
    {
        $superAdminRole = Role::findByName(RolesAndPermissionsSeeder::SUPER_ADMIN_ROLE, 'web');
        $medicoRole = Role::findByName(RolesAndPermissionsSeeder::MEDICO_ROLE, 'web');
        $recepcionRole = Role::findByName(RolesAndPermissionsSeeder::RECEPCION_ROLE, 'web');

        $admin = User::query()->updateOrCreate(
            ['email' => 'admin@sigcm.local'],
            [
                'name' => 'Administrador SIGCM',
                'password' => Hash::make('Admin2026!'),
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );
        $admin->syncRoles([$superAdminRole]);

        $medicoUser = User::query()->updateOrCreate(
            ['email' => 'medico@sigcm.local'],
            [
                'name' => 'Dr. Carlos Mendoza',
                'password' => Hash::make('Medico2026!'),
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );
        $medicoUser->syncRoles([$medicoRole]);

        $recepcionUser = User::query()->updateOrCreate(
            ['email' => 'recepcion@sigcm.local'],
            [
                'name' => 'Recepción SIGCM',
                'password' => Hash::make('Recepcion2026!'),
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );
        $recepcionUser->syncRoles([$recepcionRole]);

        // Sin perfil médico vinculado la cuenta demo no puede registrar ni firmar consultas.
        $this->call(DemoMedicoVinculadoSeeder::class);
        $this->call(DemoMultisedeSeeder::class);

        if (DB::connection()->getDriverName() === 'pgsql' && Schema::hasTable('appointments')) {
            $activeAppointments = (int) DB::table('appointments')
                ->whereIn('status', ['pending', 'confirmed', 'checked_in'])
                ->count();

            if ($activeAppointments === 0) {
                $patientIds = DB::table('patients')->orderBy('id')->limit(5)->pluck('id')->all();
                $doctorIds = DB::table('doctors')->orderBy('id')->limit(5)->pluck('id')->all();
                $today = now()->startOfDay();

                if (count($patientIds) >= 5 && count($doctorIds) >= 5) {
                    DB::table('appointments')->insert([
                        [
                            'patient_id' => $patientIds[0],
                            'doctor_id' => $doctorIds[0],
                            'created_by_user_id' => $recepcionUser->id,
                            'starts_at' => $today->copy()->setTime(9, 0),
                            'ends_at' => $today->copy()->setTime(9, 45),
                            'status' => 'checked_in',
                            'reason' => 'Control de presión arterial con registro domiciliario',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ],
                        [
                            'patient_id' => $patientIds[1],
                            'doctor_id' => $doctorIds[1],
                            'created_by_user_id' => $recepcionUser->id,
                            'starts_at' => $today->copy()->setTime(10, 0),
                            'ends_at' => $today->copy()->setTime(10, 45),
                            'status' => 'confirmed',
                            'reason' => 'Revisión de perfil tiroideo y electrocardiograma',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ],
                        [
                            'patient_id' => $patientIds[2],
                            'doctor_id' => $doctorIds[2],
                            'created_by_user_id' => $recepcionUser->id,
                            'starts_at' => $today->copy()->setTime(11, 15),
                            'ends_at' => $today->copy()->setTime(12, 0),
                            'status' => 'pending',
                            'reason' => 'Evaluación de hemoglobina glicosilada HbA1c',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ],
                        [
                            'patient_id' => $patientIds[3],
                            'doctor_id' => $doctorIds[3],
                            'created_by_user_id' => $recepcionUser->id,
                            'starts_at' => $today->copy()->addDay()->setTime(9, 30),
                            'ends_at' => $today->copy()->addDay()->setTime(10, 15),
                            'status' => 'confirmed',
                            'reason' => 'Control respiratorio y técnica inhalatoria',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ],
                        [
                            'patient_id' => $patientIds[4],
                            'doctor_id' => $doctorIds[4],
                            'created_by_user_id' => $recepcionUser->id,
                            'starts_at' => $today->copy()->addDays(2)->setTime(15, 0),
                            'ends_at' => $today->copy()->addDays(2)->setTime(15, 45),
                            'status' => 'pending',
                            'reason' => 'Seguimiento de tratamiento antirreflujo',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ],
                    ]);
                }
            }
        }
    }
}
