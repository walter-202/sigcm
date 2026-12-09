<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\Doctor;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Gestiona el vínculo exclusivo entre una cuenta de usuario y un perfil médico.
 */
final class VincularMedicoAUsuario
{
    public function vincularEnAlta(User $user, ?int $doctorId): void
    {
        if ($doctorId === null) {
            return;
        }

        DB::transaction(static function () use ($user, $doctorId): void {
            Doctor::query()
                ->where('id', $doctorId)
                ->whereNull('user_id')
                ->update(['user_id' => $user->getKey()]);
        });
    }

    public function sincronizar(User $user, ?int $doctorId): void
    {
        $userId = $user->getKey();

        DB::transaction(static function () use ($userId, $doctorId): void {
            Doctor::query()
                ->where('user_id', $userId)
                ->when($doctorId !== null, fn ($query) => $query->where('id', '!=', $doctorId))
                ->update(['user_id' => null]);

            if ($doctorId !== null) {
                Doctor::query()
                    ->where('id', $doctorId)
                    ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $userId))
                    ->update(['user_id' => $userId]);
            }
        });
    }
}
