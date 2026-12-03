<?php

declare(strict_types=1);

namespace Walter\Cobros\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Walter\Cobros\Contracts\HandlesWebhooks;
use Walter\Cobros\Data\WebhookVerification;
use Walter\Cobros\Enums\WebhookVerdict;
use Walter\Cobros\Facades\Cobros;
use Walter\Cobros\Jobs\ProcessWebhookCall;
use Walter\Cobros\Models\WebhookCall;
use Walter\Cobros\Support\CredentialStore;
use Walter\Cobros\Support\Redactor;

/**
 * Recepción de avisos de los bancos.
 *
 * Un aviso **nunca** marca un pago como pagado: se guarda redactado, se verifica
 * la firma y se encola `ProcessWebhookCall`, que consulta el estado real en el
 * banco. Sin firma válida, el aviso solo sirve como señal para consultar.
 */
final class WebhookController extends Controller
{
    public function __invoke(Request $request, string $driver, ?string $tenant = null): JsonResponse
    {
        $tenantId = $tenant === null ? null : (int) $tenant;

        $gateway = Cobros::driver($driver);

        $context = app(CredentialStore::class)->contextFor($driver, $tenantId);

        $verification = $gateway instanceof HandlesWebhooks
            ? $gateway->verify($request, $context)
            : WebhookVerification::unsignedNeedsPoll(null, 'Driver sin verificación de firma.');

        $call = WebhookCall::query()->create([
            'driver' => $driver,
            config('cobros.tenant.column', 'site_id') => $tenantId,
            'verdict' => $verification->verdict,
            'external_id' => $verification->externalId,
            'payload_redacted' => Redactor::array($request->all()),
            'error' => $verification->reason,
        ]);

        if ($verification->verdict === WebhookVerdict::Invalid) {
            return response()->json(['status' => 'ignored'], 202);
        }

        ProcessWebhookCall::dispatch($call->getKey());

        return response()->json(['status' => 'accepted'], 202);
    }
}
