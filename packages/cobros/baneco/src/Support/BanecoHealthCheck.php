<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Support;

use Throwable;
use Walter\Cobros\Baneco\Http\BanecoClient;
use Walter\Cobros\Contracts\HealthCheckResult;
use Walter\Cobros\Data\GatewayContext;

/**
 * Prueba de conexión real de Baneco.
 *
 * Autentica contra el ambiente configurado (mismo `authenticate` que usan los
 * cobros) y descarta el token en el acto: el token no se devuelve, no se
 * registra y no se cachea aquí (el cliente lo cachea solo para operar).
 *
 * Los fallos se traducen a textos propios de SIGCM; el mensaje y el código del
 * banco no salen de esta clase. Un 401/403 se reporta como credenciales
 * rechazadas, no como «configuración válida».
 */
final class BanecoHealthCheck
{
    public function __construct(private readonly BanecoClient $client) {}

    public function run(GatewayContext $context): HealthCheckResult
    {
        try {
            $baseUrl = BanecoEndpoint::resolve($context);
        } catch (Throwable $exception) {
            return HealthCheckResult::fail($exception->getMessage());
        }

        try {
            // Fuerza un login real aunque haya un token en caché: se está
            // probando la credencial, no reutilizando una sesión vieja.
            $this->client->authenticate($context, forceRefresh: true);
        } catch (Throwable $exception) {
            return HealthCheckResult::fail(self::messageFor($exception));
        }

        // En DESA (pruebas del banco) se autenticó igual: se dice explícitamente
        // contra qué ambiente, sin cambiar el resultado.
        return HealthCheckResult::ok(BanecoEndpoint::isDesa($baseUrl)
            ? BanecoMessages::text('health.desa_ok')
            : BanecoMessages::text('health.authenticated'));
    }

    /**
     * Traduce la excepción a un texto propio, sin códigos ni mensajes del banco.
     */
    private static function messageFor(Throwable $exception): string
    {
        $type = $exception::class;

        if (str_contains($type, 'AuthFailed') || str_contains($type, 'InvalidCredentials')) {
            return BanecoMessages::text('health.auth_failed');
        }

        if (str_contains($type, 'Unreachable') || str_contains($type, 'AmbiguousOutcome')) {
            return BanecoMessages::text('health.unreachable');
        }

        if (str_contains($type, 'BanecoRejected')) {
            return BanecoMessages::text('health.rejected');
        }

        return BanecoMessages::text('health.failed');
    }
}
