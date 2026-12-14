<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Impide que una cuenta desactivada acceda a rutas web protegidas fuera del panel (#111).
 */
final class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user !== null && ! (bool) $user->getAttribute('is_active')) {
            Auth::logout();
            abort(403);
        }

        return $next($request);
    }
}
