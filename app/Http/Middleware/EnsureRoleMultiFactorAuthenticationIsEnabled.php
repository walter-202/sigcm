<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Settings\SettingsReader;
use Closure;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige MFA únicamente a los roles configurados en `SecuritySettings::$mfa_required_roles`.
 */
final class EnsureRoleMultiFactorAuthenticationIsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $requiredRoles = app(SettingsReader::class)->mfaRequiredRoles();

        if ($requiredRoles === [] || ! $user->hasAnyRole($requiredRoles)) {
            return $next($request);
        }

        if (! MultiFactorChallenge::make()->hasEnabledProviders($user)) {
            return redirect()->guest(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
        }

        return $next($request);
    }
}
