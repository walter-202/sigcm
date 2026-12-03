<?php

declare(strict_types=1);

namespace Walter\Cobros\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Allowlist de IP para los avisos de los bancos.
 *
 * Si la lista del driver está vacía, no restringe (modo abierto para
 * desarrollo y para bancos que no publican rangos). Si tiene entradas, una IP
 * que no está devuelve 403 y no deja rastro del payload.
 */
final class VerifyWebhookIp
{
    public function handle(Request $request, Closure $next): Response
    {
        $driver = (string) $request->route('driver', '');

        /** @var array<string, list<string>> $allowlist */
        $allowlist = (array) config('cobros.webhooks.allowed_ips', []);

        $allowed = (array) ($allowlist[$driver] ?? $allowlist['*'] ?? []);

        if ($allowed === []) {
            return $next($request);
        }

        $ip = (string) $request->ip();

        foreach ($allowed as $entry) {
            if ($this->matches($ip, (string) $entry)) {
                return $next($request);
            }
        }

        return response()->json(['status' => 'forbidden'], 403);
    }

    /**
     * Compara IP exacta o CIDR (`10.0.0.0/8`).
     */
    private function matches(string $ip, string $entry): bool
    {
        if ($entry === $ip) {
            return true;
        }

        if (! str_contains($entry, '/')) {
            return false;
        }

        [$subnet, $bits] = explode('/', $entry, 2);

        $ipLong = ip2long($ip);
        $subnetLong = ip2long($subnet);

        if ($ipLong === false || $subnetLong === false) {
            return false;
        }

        $mask = -1 << (32 - (int) $bits);

        return ($ipLong & $mask) === ($subnetLong & $mask);
    }
}
