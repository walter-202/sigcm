<?php

namespace App\Filament\Resources\Users\Pages;

use App\Actions\Users\VincularMedicoAUsuario;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Support\Users\UserAssignmentGuard;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    /**
     * Valida roles, sedes y estado antes de guardar.
     *
     * Detiene las cuatro vías de escalada reportadas: darse `super_admin`, mover
     * la cuenta a otra sede, quitarse el propio rol de administrador y
     * desactivarse.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var User|null $actor */
        $actor = Auth::user();
        $target = $this->getRecord();

        if (! $target instanceof User) {
            return $data;
        }

        // Los campos deshabilitados no llegan en `$data`; se usa el valor actual
        // para validar el estado efectivo, no solo lo que el cliente envió.
        $roleIds = array_key_exists('roles', $data)
            ? $this->ids($data['roles'])
            : $target->roles()->pluck('roles.id')->map(fn (mixed $id): int => (int) $id)->all();

        $siteIds = array_key_exists('site_ids', $data)
            ? $this->ids($data['site_ids'])
            : $target->sites()->pluck('sites.id')->map(fn (mixed $id): int => (int) $id)->all();

        $isActive = array_key_exists('is_active', $data)
            ? (bool) $data['is_active']
            : (bool) $target->getAttribute('is_active');

        try {
            UserAssignmentGuard::assertPayload($actor, $target, $roleIds, $siteIds, $isActive);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'data.roles' => $exception->getMessage(),
            ]);
        }

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->record instanceof User && UserForm::canEditAssignments($this->record)) {
            // Se guardan desde el estado ya validado, no desde el selector: un
            // `set()` podría publicar roles o sedes fuera del alcance. En la
            // propia cuenta las asignaciones están en solo lectura y no se tocan.
            $data = $this->data ?? [];

            if (array_key_exists('roles', $data)) {
                $this->record->syncRoles($this->roleNames($this->ids($data['roles'])));
            }

            if (array_key_exists('site_ids', $data)) {
                $this->record->sites()->sync($this->ids($data['site_ids']));
            }
        }

        if ($this->record instanceof User) {
            $doctorId = $this->data['linked_doctor_id'] ?? null;

            app(VincularMedicoAUsuario::class)->sincronizar(
                $this->record,
                filled($doctorId) ? (int) $doctorId : null,
            );
        }
    }

    /**
     * Nombres de rol a partir de sus ids.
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
     * @return list<int>
     */
    private function ids(mixed $value): array
    {
        return array_values(array_map(
            static fn (mixed $id): int => (int) $id,
            is_array($value) ? $value : [$value],
        ));
    }
}
