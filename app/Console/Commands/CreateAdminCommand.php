<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Spatie\Permission\Models\Role;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * Crea el super_admin inicial solo si no existe. Nunca cambia la contraseña ni reactiva una cuenta existente.
 */
class CreateAdminCommand extends Command
{
    public const int MIN_PASSWORD_LENGTH = 12;

    protected $signature = 'sigcm:create-admin
        {--email= : Correo del administrador (por defecto ADMIN_EMAIL)}
        {--password= : Contraseña del administrador (por defecto ADMIN_PASSWORD; si falta se pide de forma oculta)}';

    protected $description = 'Crea la cuenta super_admin inicial de SIGCM si todavía no existe';

    public function handle(): int
    {
        $email = $this->resolveEmail();

        if ($email === null) {
            $this->components->error('Falta el correo: usa --email o define ADMIN_EMAIL.');

            return self::FAILURE;
        }

        $emailValidator = Validator::make(['email' => $email], ['email' => ['required', 'email']]);

        if ($emailValidator->fails()) {
            $this->components->error('El correo del administrador no es válido.');

            return self::FAILURE;
        }

        if (User::query()->where('email', $email)->exists()) {
            $this->components->info("La cuenta {$email} ya existe: no se modificó (ni contraseña, ni estado, ni roles).");

            return self::SUCCESS;
        }

        $role = Role::query()
            ->where('name', RolesAndPermissionsSeeder::SUPER_ADMIN_ROLE)
            ->where('guard_name', 'web')
            ->first();

        if ($role === null) {
            $this->components->error('No existe el rol super_admin: ejecuta antes php artisan db:seed --class=RolesAndPermissionsSeeder.');

            return self::FAILURE;
        }

        $plainPassword = $this->resolvePassword();

        if ($plainPassword === null) {
            $this->components->error('Falta la contraseña: usa --password, define ADMIN_PASSWORD o ejecuta el comando de forma interactiva.');

            return self::FAILURE;
        }

        if (mb_strlen($plainPassword) < self::MIN_PASSWORD_LENGTH) {
            $this->components->error('La contraseña debe tener al menos '.self::MIN_PASSWORD_LENGTH.' caracteres.');

            return self::FAILURE;
        }

        $admin = new User;
        $admin->forceFill([
            'name' => 'Administrador SIGCM',
            'email' => $email,
            'password' => Hash::make($plainPassword),
            'is_active' => true,
            'email_verified_at' => now(),
        ])->save();

        $admin->assignRole($role);

        $this->components->info("Se creó la cuenta super_admin {$email}.");

        return self::SUCCESS;
    }

    private function resolveEmail(): ?string
    {
        $email = $this->filledOrNull($this->option('email')) ?? $this->filledOrNull(Env::get('ADMIN_EMAIL'));

        if ($email === null && $this->input->isInteractive()) {
            $email = $this->filledOrNull(text(label: 'Correo del administrador', required: true));
        }

        return $email === null ? null : mb_strtolower(trim($email));
    }

    private function resolvePassword(): ?string
    {
        $plainPassword = $this->filledOrNull($this->option('password')) ?? $this->filledOrNull(Env::get('ADMIN_PASSWORD'));

        if ($plainPassword === null && $this->input->isInteractive()) {
            $plainPassword = $this->filledOrNull(password(label: 'Contraseña del administrador', required: true));
        }

        return $plainPassword;
    }

    private function filledOrNull(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return $value;
    }
}
