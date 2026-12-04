<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\Doctor;
use App\Models\User;
use App\Support\Users\UserAssignmentGuard;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    /**
     * Valida roles, sedes y estado antes de insertar.
     *
     * El formulario solo muestra lo permitido, pero un `set()` de Livewire puede
     * publicar cualquier id: la regla se comprueba aquí, en servidor. Se lee el
     * estado crudo del formulario porque `site_ids` es una relación y no llega
     * en los datos deshidratados.
     *
     * @throws ValidationException
     */
    protected function beforeCreate(): void
    {
        /** @var User|null $actor */
        $actor = Auth::user();

        try {
            UserAssignmentGuard::assertPayload(
                $actor,
                null,
                $this->roleIds($this->data ?? []),
                $this->siteIds($this->data ?? []),
                (bool) ($this->data['is_active'] ?? true),
            );
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'data.roles' => $exception->getMessage(),
            ]);
        }
    }

    protected function afterCreate(): void
    {
        // El pivote de sedes se guarda desde el estado validado: el select de
        // relación con `disabled()` no siempre deshidrata en el alta, y la sede
        // no puede quedar a merced del cliente.
        if (! $this->record instanceof User) {
            return;
        }

        $this->record->sites()->sync($this->siteIds($this->data ?? []));
        $this->record->syncRoles($this->roleNames($this->roleIds($this->data ?? [])));

        $doctorId = $this->data['linked_doctor_id'] ?? null;

        if (filled($doctorId)) {
            DB::transaction(function () use ($doctorId): void {
                Doctor::query()
                    ->where('id', (int) $doctorId)
                    ->whereNull('user_id')
                    ->update(['user_id' => $this->record->getKey()]);
            });
        }
    }

    /**
     * Ids de rol del payload (el `Select` multiple los entrega como lista).
     *
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    private function roleIds(array $data): array
    {
        $roles = $data['roles'] ?? [];

        return array_values(array_map(
            static fn (mixed $id): int => (int) $id,
            is_array($roles) ? $roles : [$roles],
        ));
    }

    /**
     * Nombres de rol a partir de sus ids (los permisos trabajan por nombre).
     *
     * @param  list<int>  $roleIds
     * @return list<string>
     */
    private function roleNames(array $roleIds): array
    {
        /** @var list<string> $names */
        $names = Role::query()
            ->whereIn('id', $roleIds)
            ->pluck('name')
            ->all();

        return $names;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    private function siteIds(array $data): array
    {
        $sites = $data['site_ids'] ?? [];

        return array_values(array_map(
            static fn (mixed $id): int => (int) $id,
            is_array($sites) ? $sites : [$sites],
        ));
    }
}
