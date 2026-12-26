<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

final class AccessEventPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('super_admin');
    }
}
