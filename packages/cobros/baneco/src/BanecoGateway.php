<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Walter\Cobros\Baneco\Exceptions\BanecoRejected;
use Walter\Cobros\Baneco\Http\BanecoClient;
use Walter\Cobros\Baneco\Support\BanecoAmount;
use Walter\Cobros\Baneco\Support\BanecoEndpoint;
use Walter\Cobros\Baneco\Support\BanecoMessages;
use Walter\Cobros\Baneco\Support\BanecoStatus;
use Walter\Cobros\Contracts\CancelsQrCharges;
use Walter\Cobros\Contracts\CreatesQrCharges;
use Walter\Cobros\Contracts\Gateway;
use Walter\Cobros\Contracts\HandlesWebhooks;
use Walter\Cobros\Contracts\HealthCheckResult;
use Walter\Cobros\Contracts\QueriesChargeStatus;
use Walter\Cobros\Data\ChargeStatusResult;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Data\QrRequest;
use Walter\Cobros\Data\QrResult;
use Walter\Cobros\Data\WebhookVerification;
use Walter\Cobros\Enums\GatewayCapability;
use Walter\Cobros\Exceptions\AmbiguousOutcome;
use Walter\Cobros\Exceptions\Rejected;

/**
 * Driver de Banco Económico (Baneco) para QR Simple.
 *
 * Reglas que incorpora de entrada, tomadas de las correcciones de clinic
 * (CLN-01), sin copiar su implementación:
 *
 * 1. El vencimiento local **nunca** rechaza por sí solo: `cancelQr` solo anula
 *    y el núcleo reconsulta; solo un estado `9` confirmado cierra el cobro.
 * 2. Regenerar exige anular **y esperar** la confirmación: si el banco no
 *    confirma la anulación, se lanza `Rejected` y el núcleo no genera otro QR.
 * 3. Si el banco dice pagado, se aplica: el driver devuelve `Paid` aunque el
 *    cobro se hubiera rechazado localmente (el núcleo lo manda a revisión).
 * 4. Ninguna llamada HTTP ocurre dentro de una transacción con bloqueo: el
 *    driver solo habla con el banco y no abre transacciones.
 * 5. Un aviso sin firma solo dispara una consulta de estado, nunca confirma.
 * 6. Monto distinto o pago tardío los decide el núcleo con el monto que este
 *    driver devuelve tal cual lo informó el banco.
 */
final class BanecoGateway implements CancelsQrCharges, CreatesQrCharges, Gateway, HandlesWebhooks, QueriesChargeStatus
{
    public const string NAME = 'baneco';

    public const string SIGNATURE_HEADER = 'X-Baneco-Signature';

    public function __construct(private readonly BanecoClient $client) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function capabilities(): array
    {
        return [
            GatewayCapability::QrCharges->value,
            GatewayCapability::ChargeStatus->value,
            GatewayCapability::CancelQr->value,
            GatewayCapability::Webhooks->value,
        ];
    }

    public function healthCheck(GatewayContext $context): HealthCheckResult
    {
        try {
            $baseUrl = BanecoEndpoint::resolve($context);
        } catch (\Throwable $exception) {
            return HealthCheckResult::fail($exception->getMessage());
        }

        if (! $context->isProduction() && BanecoEndpoint::isDesa($baseUrl)) {
            return HealthCheckResult::ok('Configurado contra el ambiente DESA de Baneco.');
        }

        return HealthCheckResult::ok('Configuración de Baneco válida.');
    }

    /**
     * @return array<string, array{label: string, required: bool, secret: bool, hint?: string}>
     */
    public function credentialSchema(): array
    {
        return [
            'username' => [
                'label' => 'Usuario Baneco',
                'required' => true,
                'secret' => false,
            ],
            'password' => [
                'label' => 'Contraseña Baneco',
                'required' => true,
                'secret' => true,
            ],
            'aes_key' => [
                'label' => 'Llave AES del comercio',
                'required' => true,
                'secret' => true,
                'hint' => 'Hexadecimal de 64 caracteres.',
            ],
            'account_credit' => [
                'label' => 'Cuenta de abono',
                'required' => true,
                'secret' => false,
            ],
            'branch_code' => [
                'label' => 'Código de sucursal',
                'required' => true,
                'secret' => false,
                'hint' => 'Se envía por sede.',
            ],
            'base_url' => [
                'label' => 'URL base de Baneco',
                'required' => true,
                'secret' => false,
                'hint' => 'https://… (DESA no se admite en producción)',
            ],
        ];
    }

    /**
     * Crea el QR en el banco.
     *
     * El monto va como texto decimal y se cifra con la llave del comercio; el
     * banco devuelve el identificador y la imagen del QR.
     */
    public function createQr(QrRequest $request, GatewayContext $context): QrResult
    {
        $payload = [
            'accountCredit' => (string) ($context->credentials['account_credit'] ?? ''),
            'branchCode' => (string) ($context->credentials['branch_code'] ?? ''),
            'amount' => BanecoAmount::toBankString($request->amount),
            'currency' => $request->amount->currency,
            'gloss' => $request->gloss ?? $request->description,
            'reference' => $request->reference,
            'idempotencyKey' => $request->idempotencyKey,
            'expiresAt' => Carbon::instance(
                Carbon::parse($request->expiresAt)
            )->toIso8601String(),
            'callbackUrl' => (string) ($context->options['callback_url'] ?? ''),
        ];

        try {
            $body = $this->client->createQr($payload, $context);
        } catch (BanecoRejected $exception) {
            // Mensaje propio: el crudo del banco nunca llega al usuario.
            throw Rejected::withReason(BanecoMessages::forCode($exception->bankCode), $exception->bankCode);
        }

        $externalId = $this->stringOrNull($body, ['qrId', 'transactionId', 'data.qrId', 'data.transactionId']);

        if ($externalId === null) {
            throw new AmbiguousOutcome('Baneco no devolvió el identificador del QR.');
        }

        $qrPayload = $this->stringOrNull($body, ['qr', 'qrPayload', 'qrString', 'data.qr'])
            ?? $externalId;

        return new QrResult(
            externalId: $externalId,
            qrPayload: $qrPayload,
            qrImageUrl: $this->stringOrNull($body, ['qrImageUrl', 'qrImage', 'data.qrImage']),
            bankExpiresAt: $this->parseDate($this->stringOrNull($body, ['expiresAt', 'data.expiresAt']))
                ?? Carbon::instance(Carbon::parse($request->expiresAt)),
            status: BanecoStatus::map($this->stringOrNull($body, ['status', 'responseCode', 'data.status'])),
        );
    }

    public function queryChargeStatus(string $externalId, GatewayContext $context): ChargeStatusResult
    {
        $body = $this->client->status($externalId, $context);

        $status = BanecoStatus::map(
            $this->stringOrNull($body, ['status', 'responseCode', 'data.status']),
            $this->stringOrNull($body, ['message', 'responseMessage']),
        );

        return new ChargeStatusResult(
            status: $status,
            paidAmount: BanecoAmount::fromBankString(
                $this->scalarOrNull($body, ['amount', 'paidAmount', 'data.amount', 'data.paidAmount'])
            ),
            paidAt: $this->parseDate($this->stringOrNull($body, ['paidAt', 'paymentDate', 'data.paidAt'])),
            bankReference: $this->stringOrNull($body, ['bankReference', 'transactionId', 'data.transactionId']),
            receiptNumber: $this->stringOrNull($body, ['receiptNumber', 'voucherNumber', 'data.receiptNumber']),
        );
    }

    /**
     * Anula el QR y **espera** la confirmación del banco.
     *
     * Una respuesta sin estado `9` no cuenta como anulación: se lanza `Rejected`
     * para que el núcleo no genere otro QR sobre uno que quizá sigue vivo.
     */
    public function cancelQr(string $externalId, GatewayContext $context): void
    {
        try {
            $body = $this->client->cancel($externalId, $context);
        } catch (BanecoRejected $exception) {
            throw Rejected::withReason(BanecoMessages::forCode($exception->bankCode), $exception->bankCode);
        }

        $code = $this->stringOrNull($body, ['status', 'responseCode', 'data.status']);

        if (! BanecoStatus::isCancelled($code)) {
            throw Rejected::withReason(
                BanecoMessages::text('errors.cancel_not_confirmed'),
                $code ?? 'SIN_ESTADO',
            );
        }
    }

    /**
     * Identificador del aviso, sin interpretar el pago.
     */
    public function extractExternalId(Request $request, GatewayContext $context): ?string
    {
        $payload = $request->all();

        $candidates = [
            $payload['qrId'] ?? null,
            $payload['transactionId'] ?? null,
            data_get($payload, 'data.qrId'),
            data_get($payload, 'data.transactionId'),
            $payload['external_id'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /**
     * Un aviso de Baneco nunca confirma un pago por sí solo.
     *
     * - Con firma válida: se acepta, pero el núcleo igual consulta el estado.
     * - Sin firma: solo se usa como señal para consultar (`UnsignedNeedsPoll`).
     * - Firma presente pero incorrecta: se descarta.
     *
     * Baneco no firma los avisos en QR Simple, así que el caso normal es
     * `UnsignedNeedsPoll`; cuando el banco habilite firma, se valida aquí.
     */
    public function verify(Request $request, GatewayContext $context): WebhookVerification
    {
        $externalId = $this->extractExternalId($request, $context);
        $signature = trim((string) $request->header(self::SIGNATURE_HEADER, ''));

        if ($signature === '') {
            return WebhookVerification::unsignedNeedsPoll(
                $externalId,
                BanecoMessages::text('webhook.unsigned'),
            );
        }

        $secret = (string) ($context->credentials['webhook_secret'] ?? '');

        if ($secret === '') {
            // Hay firma pero no hay secreto configurado: no se puede validar.
            return WebhookVerification::unsignedNeedsPoll(
                $externalId,
                BanecoMessages::text('webhook.secret_missing'),
            );
        }

        $expected = hash_hmac('sha256', $request->getContent(), $secret);

        if (! hash_equals($expected, $signature)) {
            return WebhookVerification::invalid(
                BanecoMessages::text('webhook.bad_signature'),
            );
        }

        return WebhookVerification::signed($externalId);
    }

    /**
     * Primer valor de texto no vacío presente en la respuesta.
     *
     * @param  array<string, mixed>  $body
     * @param  list<string>  $paths
     */
    private function stringOrNull(array $body, array $paths): ?string
    {
        $value = $this->scalarOrNull($body, $paths);

        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  list<string>  $paths
     */
    private function scalarOrNull(array $body, array $paths): string|int|float|null
    {
        foreach ($paths as $path) {
            $value = data_get($body, $path);

            if (is_string($value) || is_int($value) || is_float($value)) {
                return $value;
            }
        }

        return null;
    }

    private function parseDate(?string $value): ?Carbon
    {
        if ($value === null) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
