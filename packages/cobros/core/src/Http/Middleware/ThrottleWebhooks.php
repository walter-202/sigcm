<?php

declare(strict_types=1);

namespace Walter\Cobros\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Límite de frecuencia para webhooks entrantes según `cobros.webhooks.throttle`.
 */
final class ThrottleWebhooks
{
    public function handle(Request $request, Closure $next): Response
    {
        $maxAttempts = (int) config('cobros.webhooks.throttle.max_attempts', 120);

        if ($maxAttempts <= 0) {
            return $next($request);
        }

        $decaySeconds = max(1, (int) config('cobros.webhooks.throttle.decay_seconds', 60));
        $driver = (string) $request->route('driver', 'unknown');
        $tenant = (string) ($request->route('tenant') ?? 'global');
        $ip = (string) ($request->ip() ?? 'unknown');

        $key = "cobros:webhook:{$driver}:{$tenant}:{$ip}";

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            return response()
                ->json(['status' => 'rate_limited'], 429)
                ->header('Retry-After', (string) max(1, RateLimiter::availableIn($key)));
        }

        RateLimiter::hit($key, $decaySeconds);

        return $next($request);
    }
}
