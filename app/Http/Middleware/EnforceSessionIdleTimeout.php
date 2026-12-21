<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cierra la sesión del panel si supera el límite de inactividad configurado (#47).
 */
final class EnforceSessionIdleTimeout
{
    public const string LAST_ACTIVITY_SESSION_KEY = 'sigcm.last_activity_at';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! Filament::auth()->check()) {
            return $next($request);
        }

        $now = now()->timestamp;
        $lastActivity = $request->session()->get(self::LAST_ACTIVITY_SESSION_KEY);
        $timeoutSeconds = max(1, (int) config('session.lifetime', 30)) * 60;

        if (is_int($lastActivity) && ($now - $lastActivity) > $timeoutSeconds) {
            Filament::auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            Notification::make()
                ->title(__('sigcm.security.session_expired_inactivity'))
                ->warning()
                ->send();

            return redirect()->to(Filament::getLoginUrl());
        }

        $request->session()->put(self::LAST_ACTIVITY_SESSION_KEY, $now);

        return $next($request);
    }
}
