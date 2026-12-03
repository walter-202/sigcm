<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Http;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Walter\Cobros\Baneco\Exceptions\BanecoRejected;
use Walter\Cobros\Baneco\Support\BanecoCrypto;
use Walter\Cobros\Baneco\Support\BanecoEndpoint;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Exceptions\AmbiguousOutcome;
use Walter\Cobros\Exceptions\AuthFailed;
use Walter\Cobros\Exceptions\InvalidCredentials;
use Walter\Cobros\Exceptions\Unreachable;

/**
 * Cliente HTTP de Baneco QR Simple (API Market v1.3.0).
 *
 * Endpoints reales del banco (no inventados):
 *
 * - `POST {base}/api/authentication/authenticate` → `{responseCode, token}`
 * - `POST {base}/api/qrsimple/generateQR` → `{responseCode, qrId, qrImage}`
 * - `GET  {base}/api/qrsimple/v2/statusQR/{qrId}` → `{responseCode, statusQrCode, payment[]}`
 * - `DELETE {base}/api/qrsimple/cancelQR` con `{qrId}` en el cuerpo
 *
 * `responseCode: 0` significa **éxito de la llamada**, no un estado de cobro.
 * Cualquier otro valor es un error de negocio y se traduce a `BanecoRejected`.
 * El estado del cobro sale solo de `statusQrCode`/`statusQRCode`.
 *
 * Responsabilidades del cliente:
 *
 * - autenticar una vez y **cachear el token** por comercio/ambiente,
 * - serializar el re-login con un lock para no pedir N tokens a la vez,
 * - reintentar **una vez** cuando el banco responde 401 (token vencido),
 * - cifrar los campos sensibles con la `aes_key` del comercio,
 * - traducir fallos de red a `Unreachable`/`AmbiguousOutcome`.
 *
 * Ninguna llamada abre transacciones de base de datos: el driver se invoca
 * siempre desde fuera de `lockForUpdate` (regla del núcleo).
 */
final class BanecoClient
{
    public const string PATH_LOGIN = '/api/authentication/authenticate';

    public const string PATH_CREATE = '/api/qrsimple/generateQR';

    public const string PATH_STATUS = '/api/qrsimple/v2/statusQR';

    public const string PATH_CANCEL = '/api/qrsimple/cancelQR';

    private const int CONNECT_TIMEOUT = 10;

    private const int TIMEOUT = 25;

    /**
     * Margen de seguridad antes del `exp` del JWT.
     */
    private const int TOKEN_SAFETY_MARGIN = 120;

    private const int TOKEN_MIN_TTL = 60;

    public function __construct(
        private readonly ?CacheRepository $cache = null,
    ) {}

    /**
     * Crea el QR en el banco.
     *
     * @param  array<string, mixed>  $payload  Cuerpo ya armado por el gateway.
     * @return array<string, mixed>
     */
    public function createQr(array $payload, GatewayContext $context): array
    {
        return $this->decode($this->send('POST', self::PATH_CREATE, $payload, $context), 'generateQR');
    }

    /**
     * Autentica contra el banco y devuelve el token (para operar o para una
     * prueba de conexión). El llamador nunca debe mostrar ni registrar el token.
     */
    public function authenticate(GatewayContext $context, bool $forceRefresh = false): string
    {
        $baseUrl = BanecoEndpoint::resolve($context);

        return $this->token($baseUrl, $context, $forceRefresh);
    }

    /**
     * Consulta el estado de un QR.
     *
     * @return array<string, mixed>
     */
    public function status(string $qrId, GatewayContext $context): array
    {
        return $this->decode(
            $this->send('GET', self::PATH_STATUS.'/'.rawurlencode($qrId), [], $context),
            'statusQR',
        );
    }

    /**
     * Anula un QR no pagado.
     *
     * El banco documenta `DELETE` con `{qrId}` en el cuerpo; como `DELETE` con
     * cuerpo no es universal, se envía explícitamente con `withBody()`.
     *
     * @return array<string, mixed>
     */
    public function cancel(string $qrId, GatewayContext $context): array
    {
        return $this->decode(
            $this->send('DELETE', self::PATH_CANCEL, ['qrId' => $qrId], $context),
            'cancelQR',
        );
    }

    /**
     * Cifra un valor con la `aes_key` del contexto.
     */
    public function encrypt(string $value, GatewayContext $context): string
    {
        return $this->crypto($context)->encrypt($value);
    }

    /**
     * Cliente criptográfico del comercio.
     */
    public function crypto(GatewayContext $context): BanecoCrypto
    {
        $key = (string) ($context->credentials['aes_key'] ?? '');

        if ($key === '') {
            throw InvalidCredentials::missing('baneco', ['aes_key']);
        }

        return new BanecoCrypto($key);
    }

    /**
     * Olvida el token cacheado de un comercio (rotación de credenciales).
     */
    public function forgetToken(GatewayContext $context): void
    {
        $this->cacheStore()->forget($this->tokenCacheKey(BanecoEndpoint::resolve($context), $context));
    }

    /**
     * Envía una petición autenticada, con un único re-login ante 401.
     *
     * @param  array<string, mixed>  $payload
     */
    private function send(string $method, string $path, array $payload, GatewayContext $context): Response
    {
        $baseUrl = BanecoEndpoint::resolve($context);
        $token = $this->token($baseUrl, $context);

        $response = $this->request($baseUrl, $token, $method, $path, $payload);

        if ($response->status() === 401) {
            // Token vencido en el banco aunque no en la caché: se fuerza un
            // re-login y se reintenta una sola vez.
            $this->forgetTokenFor($baseUrl, $context);
            $token = $this->token($baseUrl, $context, forceRefresh: true);
            $response = $this->request($baseUrl, $token, $method, $path, $payload);

            if ($response->status() === 401) {
                throw AuthFailed::forDriver('baneco');
            }
        }

        return $response;
    }

    /**
     * Token de sesión, cacheado por comercio y ambiente.
     *
     * El TTL sale del `exp` del JWT (con 120 s de margen y un mínimo de 60), no
     * de un valor fijo. La clave incluye el usuario y la cuenta para que un
     * cambio de credenciales no reutilice el token viejo.
     */
    private function token(string $baseUrl, GatewayContext $context, bool $forceRefresh = false): string
    {
        $cacheKey = $this->tokenCacheKey($baseUrl, $context);

        if (! $forceRefresh) {
            $cached = $this->cacheStore()->get($cacheKey);

            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        // Lock corto: si dos procesos piden token a la vez, uno espera y reusa.
        // `Cache::lock()` existe en todos los stores; `Repository::lock()` no
        // está en el contrato, por eso se resuelve a través de la fachada.
        $lock = Cache::lock($cacheKey.':lock', 15);

        return $lock->block(15, function () use ($cacheKey, $baseUrl, $context, $forceRefresh): string {
            if (! $forceRefresh) {
                $cached = $this->cacheStore()->get($cacheKey);

                if (is_string($cached) && $cached !== '') {
                    return $cached;
                }
            }

            $result = $this->loginFor($baseUrl, $context);

            $this->cacheStore()->put($cacheKey, $result['token'], $result['ttl']);

            return $result['token'];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function request(string $baseUrl, string $token, string $method, string $path, array $payload): Response
    {
        $request = $this->prototype($baseUrl)->withToken($token);

        try {
            return match ($method) {
                'GET' => $request->get($path),
                'DELETE' => $request
                    ->withBody((string) json_encode($payload), 'application/json')
                    ->delete($path),
                default => $request->post($path, $payload),
            };
        } catch (ConnectionException) {
            // Sin respuesta no se sabe si el banco aplicó la operación: el núcleo
            // debe resolverlo consultando, nunca generando otro QR.
            throw AmbiguousOutcome::forDriver('baneco', 'la conexión se cortó antes de la respuesta');
        }
    }

    private function prototype(string $baseUrl): PendingRequest
    {
        return Http::baseUrl($baseUrl)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT);
    }

    /**
     * Interpreta la respuesta del banco.
     *
     * `responseCode` distinto de `0` es un error de negocio: nunca se acepta
     * como éxito, y su código viaja en la excepción para que el gateway lo
     * traduzca a un texto propio.
     *
     * @return array<string, mixed>
     */
    private function decode(Response $response, string $operation): array
    {
        if ($response->serverError()) {
            $this->logFailure($operation, $response, null);

            throw new AmbiguousOutcome('Baneco respondió '.$response->status().' y no se sabe si aplicó la operación.');
        }

        /** @var array<string, mixed>|null $body */
        $body = $response->json();

        if (! is_array($body)) {
            $this->logFailure($operation, $response, null);

            throw new AmbiguousOutcome('Baneco devolvió una respuesta que no es JSON.');
        }

        $code = $body['responseCode'] ?? null;
        $codeText = $code === null ? '' : trim((string) $code);

        if ($response->failed() || $codeText !== '0') {
            $bankCode = $codeText === '' ? (string) $response->status() : $codeText;

            $this->logFailure($operation, $response, $bankCode, $body);

            throw new BanecoRejected($bankCode);
        }

        return $body;
    }

    /**
     * Mensaje del banco, solo para diagnóstico interno (no se expone).
     *
     * @param  array<string, mixed>  $body
     */
    private function bankMessage(array $body): string
    {
        $candidate = $body['message'] ?? $body['description'] ?? null;

        return is_string($candidate) ? $candidate : '';
    }

    /**
     * Registro de diagnóstico sin credenciales, sin cuerpo y sin el mensaje del
     * banco en claro.
     *
     * @param  array<string, mixed>|null  $body
     */
    private function logFailure(string $operation, Response $response, ?string $bankCode, ?array $body = null): void
    {
        Log::warning('cobros.baneco.request_failed', [
            'operation' => $operation,
            'http_status' => $response->status(),
            'response_code' => $bankCode,
            'bank_message_hash' => $body === null
                ? null
                : hash('sha256', $this->bankMessage($body)),
        ]);
    }

    /**
     * TTL del token a partir del `exp` del JWT.
     */
    private function tokenTtl(string $token): int
    {
        $parts = explode('.', $token);

        if (count($parts) !== 3) {
            return 900;
        }

        $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);

        if ($payload === false) {
            return 900;
        }

        /** @var array<string, mixed>|null $claims */
        $claims = json_decode($payload, true);

        if (! is_array($claims) || ! isset($claims['exp']) || ! is_numeric($claims['exp'])) {
            return 900;
        }

        $seconds = (int) $claims['exp'] - now()->getTimestamp() - self::TOKEN_SAFETY_MARGIN;

        return max(self::TOKEN_MIN_TTL, $seconds);
    }

    /**
     * Login para una base ya resuelta (uso interno del lock).
     *
     * @return array{token: string, ttl: int}
     */
    private function loginFor(string $baseUrl, GatewayContext $context): array
    {
        $username = (string) ($context->credentials['username'] ?? '');
        $password = (string) ($context->credentials['password'] ?? '');

        if ($username === '' || $password === '') {
            throw InvalidCredentials::missing('baneco', array_values(array_filter([
                $username === '' ? 'username' : null,
                $password === '' ? 'password' : null,
            ])));
        }

        try {
            $response = $this->prototype($baseUrl)
                ->post(self::PATH_LOGIN, [
                    'userName' => $username,
                    'password' => $this->encrypt($password, $context),
                ]);
        } catch (ConnectionException) {
            throw Unreachable::forDriver('baneco', 'no se pudo autenticar con el banco');
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw AuthFailed::forDriver('baneco');
        }

        $body = $this->decode($response, 'authentication');

        $token = $body['token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw AuthFailed::forDriver('baneco');
        }

        return ['token' => $token, 'ttl' => $this->tokenTtl($token)];
    }

    private function tokenCacheKey(string $baseUrl, GatewayContext $context): string
    {
        $identity = sprintf(
            '%s|%s',
            (string) ($context->credentials['username'] ?? ''),
            (string) ($context->credentials['account_credit'] ?? ''),
        );

        return 'cobros:baneco:token:'.sha1($baseUrl.'|'.$context->fingerprint().'|'.hash('sha256', $identity));
    }

    private function forgetTokenFor(string $baseUrl, GatewayContext $context): void
    {
        $this->cacheStore()->forget($this->tokenCacheKey($baseUrl, $context));
    }

    private function cacheStore(): CacheRepository
    {
        return $this->cache ?? Cache::store();
    }
}
