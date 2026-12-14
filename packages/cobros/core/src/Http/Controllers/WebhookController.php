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

        $redacted = Redactor::array($request->all());

        if ($this->isDuplicate($driver, $tenantId, $verification, $redacted)) {
            return response()->json(['status' => 'duplicate'], 202);
        }

        $call = WebhookCall::query()->create([
            'driver' => $driver,
            config('cobros.tenant.column', 'site_id') => $tenantId,
            'verdict' => $verification->verdict,
            'external_id' => $verification->externalId,
            'payload_redacted' => $redacted,
            'error' => $verification->reason,
        ]);

        if ($verification->verdict === WebhookVerdict::Invalid) {
            return response()->json(['status' => 'ignored'], 202);
        }

        ProcessWebhookCall::dispatch($call->getKey());

        return response()->json(['status' => 'accepted'], 202);
    }

    /**
     * Evita duplicar avisos idénticos dentro de la ventana de tolerancia configurada.
     *
     * @param  array<string, mixed>  $redacted
     */
    private function isDuplicate(
        string $driver,
        ?int $tenantId,
        WebhookVerification $verification,
        array $redacted,
    ): bool {
        if ($verification->externalId === null) {
            return false;
        }

        $toleranceSeconds = max(0, (int) config('cobros.webhooks.tolerance_seconds', 300));

        if ($toleranceSeconds === 0) {
            return false;
        }

        $tenantColumn = (string) config('cobros.tenant.column', 'site_id');
        $encoded = json_encode($redacted);

        $recent = WebhookCall::query()
            ->withoutGlobalScopes()
            ->where('driver', $driver)
            ->when(
                $tenantId === null,
                static fn ($query) => $query->whereNull($tenantColumn),
                static fn ($query) => $query->where($tenantColumn, $tenantId),
            )
            ->where('external_id', $verification->externalId)
            ->where('verdict', $verification->verdict->value)
            ->where('created_at', '>=', now()->subSeconds($toleranceSeconds))
            ->orderByDesc('id')
            ->limit(5)
            ->get(['payload_redacted']);

        foreach ($recent as $existing) {
            if (json_encode($existing->payload_redacted) === $encoded) {
                return true;
            }
        }

        return false;
    }
}
