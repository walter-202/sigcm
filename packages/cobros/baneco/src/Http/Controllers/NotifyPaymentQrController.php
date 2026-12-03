<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Walter\Cobros\Http\Controllers\WebhookController;

/**
 * Alias del aviso de Baneco (`qrsimple/notifyPaymentQR`).
 *
 * El banco publica a una ruta fija sin el nombre del driver; este controlador
 * la mapea al controlador genérico del núcleo con `driver = baneco`, para que
 * el aviso pase por la misma verificación, redacción y consulta de estado.
 *
 * Un aviso nunca marca pagado por sí solo: el núcleo encola la consulta.
 *
 * Baneco espera el ack `{"responseCode": 0, "message": ""}` con HTTP 200 en
 * todos los casos, incluido el aviso descartado por firma inválida: se responde
 * lo mismo para no revelar al emisor si su firma pasó. El motivo queda en el
 * log de diagnóstico, no en la respuesta.
 */
final class NotifyPaymentQrController extends Controller
{
    public function __invoke(Request $request, WebhookController $core): JsonResponse
    {
        // La sede llega como query (`?site_id=3`) o en el cuerpo; sin sede el
        // aviso no se puede atribuir a un comercio y solo se registra.
        $tenant = $request->query('site_id')
            ?? $request->query('tenant')
            ?? $request->input('site_id');

        $response = $core($request, 'baneco', $tenant === null ? null : (string) $tenant);

        if ($response->getStatusCode() >= 400) {
            // El núcleo respondió con error: se ack igual para que el banco no
            // reintente en bucle, y se deja rastro para diagnóstico.
            Log::warning('cobros.baneco.webhook_error', [
                'http_status' => $response->getStatusCode(),
            ]);
        }

        return response()->json([
            'responseCode' => 0,
            'message' => '',
        ], 200);
    }
}
