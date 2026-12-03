<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Support;

use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Exceptions\InvalidCredentials;

/**
 * Comprueba el host de Baneco antes de cada llamada.
 *
 * Reglas duras:
 *
 * - solo HTTPS (el banco rechaza HTTP y nosotros no enviamos credenciales en
 *   claro),
 * - en producción el ambiente `DESA` (pruebas del banco) está prohibido: un
 *   `base_url` de DESA con credenciales de producción no debe ni intentarse.
 */
final class BanecoEndpoint
{
    /**
     * Valor de `base_url` que usa Baneco para su ambiente de pruebas.
     */
    public const string DESA_MARKER = 'desa';

    /**
     * Valida la URL del contexto y la devuelve sin barra final.
     *
     * @throws InvalidCredentials
     */
    public static function resolve(GatewayContext $context): string
    {
        $baseUrl = trim((string) ($context->options['base_url'] ?? $context->credentials['base_url'] ?? ''));

        if ($baseUrl === '') {
            throw InvalidCredentials::missing('baneco', ['base_url']);
        }

        $parts = parse_url($baseUrl);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new InvalidCredentials('La base_url de Baneco no es una URL válida.');
        }

        if (strtolower((string) $parts['scheme']) !== 'https') {
            throw new InvalidCredentials('La base_url de Baneco debe usar HTTPS.');
        }

        $host = strtolower((string) $parts['host']);
        $path = strtolower((string) ($parts['path'] ?? ''));

        if ($context->isProduction() && (str_contains($host, self::DESA_MARKER) || str_contains($path, self::DESA_MARKER))) {
            throw new InvalidCredentials(
                'El ambiente DESA de Baneco no se puede usar en producción: cambia la base_url a la de producción.'
            );
        }

        return rtrim($baseUrl, '/');
    }

    /**
     * Indica si la URL apunta al ambiente de pruebas del banco.
     */
    public static function isDesa(string $baseUrl): bool
    {
        $lower = strtolower($baseUrl);

        return str_contains($lower, self::DESA_MARKER);
    }
}
