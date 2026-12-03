<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Walter\Cobros\Http\Controllers\WebhookController;

/**
 * Alias del aviso de Baneco (`qrsimple/notifyPaymentQR`).
 *
 * El banco publica a una ruta fija sin el nombre del driver; este controlador
 * la mapea al controlador genérico del núcleo con `driver = baneco`, para que
 * el aviso pase por la misma verificación, redacción y consulta de estado.
 *
 * Un aviso nunca marca pagado por sí solo: el núcleo encola la consulta.
 */
final class NotifyPaymentQrController extends Controller
{
    public function __invoke(Request $request, WebhookController $core): JsonResponse
    {
        // La sede viaja como query (`?site_id=3`) o en el cuerpo, según cómo la
        // configure el comercio al registrar el callback en el banco.
        $tenant = $request->query('site_id')
            ?? $request->query('tenant')
            ?? $request->input('site_id');

        return $core($request, 'baneco', $tenant === null ? null : (string) $tenant);
    }
}
