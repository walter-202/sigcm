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
use Walter\Cobros\Enums\ChargeStatus;
use Walter\Cobros\Enums\GatewayCapability;
use Walter\Cobros\Exceptions\AmbiguousOutcome;
use Walter\Cobros\Exceptions\Rejected;

/**
 * Driver de Banco Económico (Baneco) para QR Simple, API Market v1.3.0.
 *
 * Reglas que incorpora de entrada, tomadas de las correcciones de clinic
 * (CLN-01), sin copiar su implementación:
 *
 * 1. El vencimiento local **nunca** rechaza por sí solo: `cancelQr` solo anula
 *    y el núcleo reconsulta; solo un `statusQrCode` 9 confirmado cierra el cobro.
 * 2. Regenerar exige anular **y esperar** la confirmación: si el banco no
 *    confirma la anulación, se lanza `Rejected` y el núcleo no genera otro QR.
 * 3. Si el banco dice pagado, se aplica: el driver devuelve `Paid` con el monto
 *    y la fecha informados por el banco, aunque el cobro se hubiera rechazado
 *    localmente (el núcleo lo manda a revisión).
 * 4. Ninguna llamada HTTP ocurre dentro de una transacción con bloqueo: el
 *    driver solo habla con el banco y no abre transacciones.
 * 5. Un aviso sin firma solo dispara una consulta de estado, nunca confirma.
 *
 * El texto que devuelve el banco nunca sale al usuario: `RemoteStatus.message`
 * y las excepciones usan textos propios de `BanecoMessages`.
 */
final class BanecoGateway implements CancelsQrCharges, CreatesQrCharges, Gateway, HandlesWebhooks, QueriesChargeStatus
{
    public const string NAME = 'baneco';

    public const string SIGNATURE_HEADER = 'X-Baneco-Signature';

    /**
     * Moneda por omisión del QR Simple.
     */
    public const string DEFAULT_CURRENCY = 'BOB';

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
                'hint' => '32 caracteres tal como los entrega el banco.',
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
                'hint' => 'https://apimkt.baneco.com.bo/ApiGateway (DESA no se admite en producción)',
            ],
            'webhook_secret' => [
                'label' => 'Secreto de firma de avisos',
                'required' => false,
                'secret' => true,
                'hint' => 'Opcional: si se define, se valida la firma HMAC del aviso.',
            ],
        ];
    }

    /**
     * Crea el QR en el banco.
     *
     * Cuerpo real de `generateQR`: `transactionId` estable por intento,
     * `accountCredit` **cifrado**, `amount` numérico (desde centavos, sin
     * float), `dueDate` como fecha y `singleUse`/`modifyAmount` fijos.
     */
    public function createQr(QrRequest $request, GatewayContext $context): QrResult
    {
        $payload = [
            'transactionId' => $this->transactionId($request),
            'accountCredit' => $this->client->encrypt(
                (string) ($context->credentials['account_credit'] ?? ''),
                $context,
            ),
            'currency' => $request->amount->currency ?: self::DEFAULT_CURRENCY,
            'amount' => BanecoAmount::toBankNumber($request->amount),
            'description' => $request->gloss ?? $request->description,
            'dueDate' => Carbon::instance(Carbon::parse($request->expiresAt))->format('Y-m-d'),
            'singleUse' => true,
            'modifyAmount' => false,
        ];

        $branchCode = (string) ($context->credentials['branch_code'] ?? '');

        if ($branchCode !== '') {
            $payload['branchCode'] = $branchCode;
        }

        try {
            $body = $this->client->createQr($payload, $context);
        } catch (BanecoRejected $exception) {
            throw Rejected::withReason(BanecoMessages::forCode($exception->bankCode), $exception->bankCode);
        }

        $qrId = $this->stringOrNull($body, 'qrId');

        if ($qrId === null) {
            throw new AmbiguousOutcome('Baneco no devolvió el identificador del QR (qrId).');
        }

        // `qrImage` es la imagen del QR en base64, según el PDF.
        $qrImage = $this->stringOrNull($body, 'qrImage');

        return new QrResult(
            externalId: $qrId,
            qrPayload: $qrImage ?? '',
            qrImageUrl: null,
            bankExpiresAt: Carbon::instance(Carbon::parse($request->expiresAt)),
            status: BanecoStatus::map(BanecoStatus::PENDING),
        );
    }

    public function queryChargeStatus(string $externalId, GatewayContext $context): ChargeStatusResult
    {
        $body = $this->client->status($externalId, $context);

        // El estado sale solo de statusQrCode/statusQRCode.
        $status = BanecoStatus::fromResponse($body);

        // El detalle del pago viene en `payment[0]` cuando existe.
        /** @var array<string, mixed> $payment */
        $payment = is_array($body['payment'][0] ?? null) ? $body['payment'][0] : [];

        return new ChargeStatusResult(
            status: $status,
            paidAmount: BanecoAmount::fromBankString($payment['amount'] ?? null),
            paidAt: $this->parsePaymentMoment($payment),
            bankReference: $this->stringOrNull($payment, 'transactionId'),
            receiptNumber: null,
        );
    }

    /**
     * Anula el QR y **espera** la confirmación del banco.
     *
     * `cancelQR` responde `responseCode: 0` cuando la anulación se registró; la
     * confirmación definitiva es el `statusQrCode` 9. Si el banco no confirma,
     * se lanza `Rejected` para que el núcleo no genere otro QR sobre uno vivo.
     */
    public function cancelQr(string $externalId, GatewayContext $context): void
    {
        try {
            $this->client->cancel($externalId, $context);
        } catch (BanecoRejected $exception) {
            throw Rejected::withReason(BanecoMessages::forCode($exception->bankCode), $exception->bankCode);
        }

        $confirmation = BanecoStatus::fromResponse($this->client->status($externalId, $context));

        if ($confirmation->status !== ChargeStatus::Cancelled) {
            throw Rejected::withReason(
                BanecoMessages::text('errors.cancel_not_confirmed'),
                $confirmation->rawCode,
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
     * Identificador estable por intento (B6): no se regenera en reintentos.
     */
    private function transactionId(QrRequest $request): string
    {
        return $request->idempotencyKey !== ''
            ? $request->idempotencyKey
            : $request->reference;
    }

    /**
     * Primer valor de texto no vacío del cuerpo para una clave.
     *
     * @param  array<string, mixed>  $body
     */
    private function stringOrNull(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;

        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * Fecha y hora del pago a partir de los campos `date`/`time` del banco.
     *
     * @param  array<string, mixed>  $payment
     */
    private function parsePaymentMoment(array $payment): ?Carbon
    {
        $date = $this->stringOrNull($payment, 'date');
        $time = $this->stringOrNull($payment, 'time');

        if ($date === null) {
            return null;
        }

        try {
            return $time === null
                ? Carbon::parse($date)
                : Carbon::parse($date.' '.$time);
        } catch (\Throwable) {
            return null;
        }
    }
}
