<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Doctor;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * Vincula la cuenta demo `medico@sigcm.local` con un perfil de `doctors`.
 *
 * Sin este vínculo el panel deja al usuario médico sin perfil profesional y no
 * puede registrar ni firmar consultas propias (#5). Vive en un seeder demo
 * aparte porque en producción `DatabaseSeeder` solo ejecuta
 * {@see RolesAndPermissionsSeeder}; este archivo no crea ni reescribe cuentas.
 *
 *   php artisan db:seed --class=DemoMedicoVinculadoSeeder
 */
class DemoMedicoVinculadoSeeder extends Seeder
{
    use WithoutModelEvents;

    public const string DEMO_MEDICO_EMAIL = 'medico@sigcm.local';

    /**
     * Matrícula del perfil sembrado que corresponde al médico de demostración.
     */
    public const string DEMO_PROFESSIONAL_LICENSE = 'CMP-LP-40812';

    public function run(): void
    {
        $medico = User::query()->where('email', self::DEMO_MEDICO_EMAIL)->first();

        if ($medico === null) {
            $this->command?->warn('No existe la cuenta demo '.self::DEMO_MEDICO_EMAIL.'; ejecuta antes DatabaseSeeder.');

            return;
        }

        $doctor = $medico->doctor
            ?? $this->releasableSeededDoctor()
            ?? $this->firstUnlinkedDoctor()
            ?? $this->createDoctorProfile();

        if ((int) $doctor->user_id !== (int) $medico->getKey()) {
            $doctor->forceFill(['user_id' => $medico->getKey()])->save();
        }

        $this->command?->info("Cuenta {$medico->email} vinculada al perfil médico #{$doctor->getKey()}.");
    }

    /**
     * Perfil del médico de demostración cuando su cuenta institucional está
     * deshabilitada (la siembra base la deja bloqueada) o sin dueño.
     */
    private function releasableSeededDoctor(): ?Doctor
    {
        $doctor = Doctor::query()
            ->where('professional_license', self::DEMO_PROFESSIONAL_LICENSE)
            ->first();

        if ($doctor === null) {
            return null;
        }

        $owner = $doctor->user;

        return $owner === null || ! $owner->is_active ? $doctor : null;
    }

    /**
     * Reutiliza un perfil sembrado sin cuenta para no duplicar profesionales.
     */
    private function firstUnlinkedDoctor(): ?Doctor
    {
        return Doctor::query()->whereNull('user_id')->orderBy('id')->first();
    }

    /**
     * Alta mínima cuando la base no trae perfiles médicos disponibles.
     */
    private function createDoctorProfile(): Doctor
    {
        return Doctor::query()->create([
            'first_names' => 'Carlos Alejandro',
            'last_names' => 'Mendoza Salazar',
            'professional_license' => 'CMP-LP-DEMO-MEDICO',
            'specialty' => 'Medicina Interna',
            'is_active' => true,
        ]);
    }
}
