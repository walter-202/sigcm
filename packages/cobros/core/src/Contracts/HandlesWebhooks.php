<?php

declare(strict_types=1);

namespace Walter\Cobros\Contracts;

use Illuminate\Http\Request;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Data\WebhookVerification;

/**
 * Capacidad: recibir y verificar avisos del banco.
 */
interface HandlesWebhooks
{
    /**
     * Normaliza el identificador externo del aviso, sin interpretar el pago.
     */
    public function extractExternalId(Request $request, GatewayContext $context): ?string;

    /**
     * Decide si el aviso está firmado, si hay que consultar el estado o si es
     * inválido. Nunca confirma un pago por sí solo.
     */
    public function verify(Request $request, GatewayContext $context): WebhookVerification;
}
