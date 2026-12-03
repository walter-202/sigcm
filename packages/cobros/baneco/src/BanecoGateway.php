<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Walter\Cobros\Baneco\Exceptions\BanecoRejected;
use Walter\Cobros\Baneco\Http\BanecoClient;
use Walter\Cobros\Baneco\Support\BanecoAmount;
use Walter\Cobros\Baneco\Support\BanecoHealthCheck;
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

    /**
     * Prueba de conexión **real**: autentica contra el ambiente configurado.
     *
     * Antes solo validaba la URL; una contraseña equivocada se reportaba como
     * OK. El token se descarta en el acto y los fallos se traducen a textos
     * propios de SIGCM (nunca el mensaje crudo del banco).
     */
    public function healthCheck(GatewayContext $context): HealthCheckResult
    {
        return (new BanecoHealthCheck($this->client))->run($context);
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

        // `qrImage` es la **imagen PNG** del QR en base64 (API Market v1.3.0).
        // Se expone como data URI para que la UI la pinte directamente; no es un
        // payload EMV y no debe viajar en `qrPayload`.
        $qrImage = $this->stringOrNull($body, 'qrImage');

        if ($qrImage === null) {
            throw new AmbiguousOutcome('Baneco no devolvió la imagen del QR (qrImage).');
        }

        $qrImageUrl = str_starts_with($qrImage, 'data:')
            ? $qrImage
            : 'data:image/png;base64,'.$qrImage;

        return new QrResult(
            externalId: $qrId,
            qrPayload: '',
            qrImageUrl: $qrImageUrl,
            bankExpiresAt: Carbon::instance(Carbon::parse($request->expiresAt)),
            status: BanecoStatus::map(BanecoStatus::PENDING),
        );
    }

    public function queryChargeStatus(string $externalId, GatewayContext $context): ChargeStatusResult
    {
        $body = $this->client->status($externalId, $context);

        // El estado sale solo de statusQrCode/statusQRCode.
        $status = BanecoStatus::fromResponse($body);

        // `payment` viene como lista (fixture de clinic) o como objeto único
        // (tabla del PDF): se aceptan las dos formas.
        $payment = $this->firstPayment($body);

        return new ChargeStatusResult(
            status: $status,
            paidAmount: BanecoAmount::fromBankString($payment['amount'] ?? null),
            paidAt: $this->parsePaymentMoment($payment),
            bankReference: $this->stringOrNull($payment, 'transactionId'),
            receiptNumber: null,
        );
    }

    /**
     * Primer pago de la respuesta de estado.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function firstPayment(array $body): array
    {
        $payment = $body['payment'] ?? $body['payments'] ?? null;

        if (is_array($payment) && array_is_list($payment)) {
            $first = $payment[0] ?? null;

            return is_array($first) ? $first : [];
        }

        return is_array($payment) ? $payment : [];
    }

    /**
     * Anula el QR y **espera** la confirmación del banco.
     *
     * Se consulta el estado después de pedir la anulación, aunque `cancelQR`
     * devuelva un error de negocio: el banco pudo cobrarlo justo antes.
     *
     * - `statusQrCode` 9 (anulado) → retorna.
     * - `statusQrCode` 1 (pagado) → **retorna sin lanzar**: el núcleo, que
     *   reconsulta tras un `cancelStrict` exitoso, aplicará ese pago en vez de
     *   crear un segundo QR. Lanzar aquí perdía un pago real (regresión de #98).
     * - Pendiente, desconocido, timeout o error sin estado → `Rejected` /
     *   `AmbiguousOutcome`, para que el núcleo no genere otro QR sobre uno vivo.
     */
    public function cancelQr(string $externalId, GatewayContext $context): void
    {
        $cancelFailed = false;
        $cancelCode = null;

        try {
            $this->client->cancel($externalId, $context);
        } catch (BanecoRejected $exception) {
            // Un rechazo al anular no impide averiguar qué pasó con el cobro.
            $cancelFailed = true;
            $cancelCode = $exception->bankCode;
        }

        $confirmation = BanecoStatus::fromResponse($this->client->status($externalId, $context));

        // Pagado o anulado: en ambos casos el QR ya no puede cobrarse de nuevo.
        if ($confirmation->status === ChargeStatus::Paid || $confirmation->status === ChargeStatus::Cancelled) {
            return;
        }

        if ($cancelFailed) {
            throw Rejected::withReason(
                BanecoMessages::forCode((string) $cancelCode),
                (string) $cancelCode,
            );
        }

        throw Rejected::withReason(
            BanecoMessages::text('errors.cancel_not_confirmed'),
            $confirmation->rawCode,
        );
    }

    /**
     * Identificador del aviso, sin interpretar el pago.
     *
     * El aviso oficial de Baneco anida el QR en `payment.qrId`:
     *
     *     {"payment": {"qrId": "26082901016246000074", "transactionId": "3161056", …}}
     *
     * Se resuelve en este orden: `payment.qrId`, `payment.qr_id`, y en la raíz
     * `qrId`/`qr_id`/`transactionId`. El `transactionId` **anidado** no se usa
     * como `external_id`: es la referencia del banco, no el identificador del QR.
     * Tampoco se leen ni persisten `senderName` ni datos del pagador.
     */
    public function extractExternalId(Request $request, GatewayContext $context): ?string
    {
        $payload = $request->all();

        $payment = is_array($payload['payment'] ?? null) ? $payload['payment'] : [];

        $candidates = [
            $payment['qrId'] ?? null,
            $payment['qr_id'] ?? null,
            $payload['qrId'] ?? null,
            $payload['qr_id'] ?? null,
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
     * Fecha y hora del pago.
     *
     * La fixture oficial de clinic usa `paymentDate` (`2021-06-14T00:00:00`,
     * con la hora siempre a cero) y `paymentTime` (`17:06:29`). Se aceptan
     * también `date`/`time` por compatibilidad, y se recorta la parte horaria de
     * `paymentDate` cuando viene en cero, como hace clinic.
     *
     * @param  array<string, mixed>  $payment
     */
    private function parsePaymentMoment(array $payment): ?Carbon
    {
        $date = $this->stringOrNull($payment, 'paymentDate')
            ?? $this->stringOrNull($payment, 'date');
        $time = $this->stringOrNull($payment, 'paymentTime')
            ?? $this->stringOrNull($payment, 'time');

        if ($date === null) {
            return null;
        }

        // `2021-06-14T00:00:00` → `2021-06-14`: la hora real viene aparte.
        if (str_contains($date, 'T')) {
            [$datePart, $timePart] = explode('T', $date, 2) + [1 => ''];

            $date = $datePart;

            if ($time === null && $timePart !== '' && ! str_starts_with($timePart, '00:00:00')) {
                $time = $timePart;
            }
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
