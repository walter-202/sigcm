<?php

declare(strict_types=1);

namespace Walter\Cobros\Contracts;

use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Enums\GatewayCapability;

/**
 * Contrato base de cualquier pasarela de cobro.
 *
 * Cada banco implementa además solo las capacidades que sabe hacer
 * (`CreatesQrCharges`, `QueriesChargeStatus`, …); el núcleo decide qué flujo
 * ofrecer mirando `capabilities()`.
 */
interface Gateway
{
    /**
     * Identificador corto del driver (`fake`, `baneco`, …).
     */
    public function name(): string;

    /**
     * Capacidades soportadas, como lista de claves de
     * {@see GatewayCapability}.
     *
     * @return list<string>
     */
    public function capabilities(): array;

    /**
     * Comprueba que el driver está configurado y alcanzable con las credenciales
     * del contexto. No debe lanzar excepciones por red: devuelve el resultado.
     */
    public function healthCheck(GatewayContext $context): HealthCheckResult;

    /**
     * Esquema de las credenciales que espera el driver, para que la UI de
     * administración pinte los campos sin conocer al banco.
     *
     * @return array<string, array{label: string, required: bool, secret: bool, hint?: string}>
     */
    public function credentialSchema(): array;
}
