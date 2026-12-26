<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ConsentTemplate;
use App\Models\User;

final class ConsentTemplatePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->create($user) || app(PatientConsentPolicy::class)->viewAny($user);
    }

    public function view(User $user, ConsentTemplate $template): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->is_active && ! $user->hasRole('recepcion') && $user->hasRole('super_admin')
            && $user->can('View:Settings');
    }

    public function update(User $user, ConsentTemplate $template): bool
    {
        return $this->create($user);
    }

    public function delete(User $user, ConsentTemplate $template): bool
    {
        return false;
    }
}
