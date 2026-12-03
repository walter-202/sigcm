<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Walter\Cobros\Baneco\BanecoGateway;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Http\Controllers\WebhookController;
use Walter\Cobros\Models\Payment;

/**
 * Alias del aviso de Baneco (`qrsimple/notifyPaymentQR`).
 *
 * El banco publica a una ruta fija sin el nombre del driver; este controlador la
 * mapea al controlador genérico del núcleo con `driver = baneco`.
 *
 * **La sede sale del QR, no del query.** El `?site_id` de la URL es público y se
 * puede falsificar: si se usara para cargar credenciales, un aviso sin firma a
 * `?site_id=2` con el `qrId` de la sede 1 se verificaría con el secreto de la
 * sede 2 (o con ninguno) y el job acabaría consultando el pago de la sede 1. El
 * `qrId` se busca en `cobros_payments.external_id` (índice único por driver) y
 * se pasa la sede del pago. `?site_id` queda solo como pista para el log.
 *
 * Sin pago conocido no se usa ninguna credencial de comercio: el aviso se
 * registra y se responde el ack, sin disparar consulta.
 *
 * Baneco espera `{"responseCode": 0, "message": ""}` con HTTP 200 en todos los
 * casos, también en un aviso descartado, para no revelar al emisor si su firma
 * pasó. El motivo queda en el log de diagnóstico.
 */
final class NotifyPaymentQrController extends Controller
{
    public function __invoke(Request $request, WebhookController $core): JsonResponse
    {
        $gateway = app(BanecoGateway::class);
        $qrId = $gateway->extractExternalId($request, new GatewayContext);

        $hintedSite = $request->query('site_id') ?? $request->query('tenant');

        $ownerSite = $this->ownerSiteFor($qrId);

        if ($ownerSite === null && $hintedSite !== null) {
            // Pista ignorada: no se usa para elegir credenciales.
            Log::info('cobros.baneco.webhook_site_hint_ignored', [
                'qr_id_present' => $qrId !== null,
            ]);
        }

        // El aviso real trae datos del pagador (`senderName`, documento, cuenta)
        // que no hacen falta para cobrar y no deben quedar en la bitácora. Se
        // reemplaza el cuerpo por la lista blanca de campos operativos.
        $request->replace($this->operationalPayload($request->all(), $qrId));

        $response = $core($request, BanecoGateway::NAME, $ownerSite === null ? null : (string) $ownerSite);
        $status = $response->getStatusCode();

        if ($status >= 400) {
            Log::warning('cobros.baneco.webhook_error', [
                'http_status' => $status,
                'qr_id_present' => $qrId !== null,
                'site_resolved' => $ownerSite,
            ]);
        }

        return response()->json([
            'responseCode' => 0,
            'message' => '',
        ], 200);
    }

    /**
     * Subconjunto operativo del aviso, sin datos personales.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function operationalPayload(array $payload, ?string $qrId): array
    {
        $payment = is_array($payload['payment'] ?? null) ? $payload['payment'] : [];

        $clean = [];

        if ($qrId !== null) {
            $clean['qrId'] = $qrId;
        }

        foreach (['transactionId', 'amount', 'currency', 'status'] as $key) {
            if (isset($payment[$key]) && (is_string($payment[$key]) || is_int($payment[$key]) || is_float($payment[$key]))) {
                $clean[$key] = $payment[$key];
            }
        }

        return $clean === [] ? [] : ['payment' => $clean];
    }

    /**
     * Sede dueña del pago al que pertenece el `qrId`.
     *
     * Se busca sin los scopes de tenant: el aviso llega sin sede activa y el
     * `qrId` es único por driver.
     */
    private function ownerSiteFor(?string $qrId): ?int
    {
        if ($qrId === null) {
            return null;
        }

        /** @var class-string<Payment> $paymentModel */
        $paymentModel = CobrosServiceProvider::paymentModel();

        $siteColumn = (string) config('cobros.tenant.column', 'site_id');

        /** @var Payment|null $payment */
        $payment = $paymentModel::query()
            ->withoutGlobalScopes()
            ->where('driver', BanecoGateway::NAME)
            ->where('external_id', $qrId)
            ->first();

        if (! $payment instanceof Payment) {
            return null;
        }

        $site = $payment->getAttribute($siteColumn);

        return $site === null ? null : (int) $site;
    }
}
