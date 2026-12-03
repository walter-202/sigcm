<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Http;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Walter\Cobros\Baneco\Exceptions\BanecoRejected;
use Walter\Cobros\Baneco\Support\BanecoCrypto;
use Walter\Cobros\Baneco\Support\BanecoEndpoint;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Exceptions\AmbiguousOutcome;
use Walter\Cobros\Exceptions\AuthFailed;
use Walter\Cobros\Exceptions\InvalidCredentials;
use Walter\Cobros\Exceptions\Unreachable;

/**
 * Cliente HTTP de Baneco QR Simple.
 *
 * Responsabilidades:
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
    /**
     * Endpoints de QR Simple.
     */
    public const string PATH_LOGIN = '/qrsimple/login';

    public const string PATH_CREATE = '/qrsimple/createQr';

    public const string PATH_STATUS = '/qrsimple/status';

    public const string PATH_CANCEL = '/qrsimple/cancel';

    private const int CONNECT_TIMEOUT = 10;

    private const int TIMEOUT = 25;

    public function __construct(
        private readonly ?CacheRepository $cache = null,
    ) {}

    /**
     * Crea el QR en el banco.
     *
     * @param  array<string, mixed>  $payload  Campos ya listos (monto, glosa, referencia).
     * @return array<string, mixed>
     */
    public function createQr(array $payload, GatewayContext $context): array
    {
        return $this->send('POST', self::PATH_CREATE, $payload, $context);
    }

    /**
     * Consulta el estado de un QR.
     *
     * @return array<string, mixed>
     */
    public function status(string $externalId, GatewayContext $context): array
    {
        return $this->send('POST', self::PATH_STATUS, [
            'qrId' => $externalId,
            'transactionId' => $externalId,
        ], $context);
    }

    /**
     * Anula un QR no pagado.
     *
     * @return array<string, mixed>
     */
    public function cancel(string $externalId, GatewayContext $context): array
    {
        return $this->send('POST', self::PATH_CANCEL, [
            'qrId' => $externalId,
            'transactionId' => $externalId,
        ], $context);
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
     * Envía una petición autenticada, con un único re-login ante 401.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $payload, GatewayContext $context): array
    {
        $baseUrl = BanecoEndpoint::resolve($context);
        $token = $this->token($baseUrl, $context);

        $response = $this->request($baseUrl, $token, $method, $path, $payload);

        if ($response->status() === 401) {
            // Token vencido en el banco aunque no en la caché: se fuerza un
            // re-login y se reintenta una sola vez.
            $this->forgetToken($baseUrl, $context);
            $token = $this->token($baseUrl, $context, forceRefresh: true);
            $response = $this->request($baseUrl, $token, $method, $path, $payload);

            if ($response->status() === 401) {
                throw AuthFailed::forDriver('baneco');
            }
        }

        return $this->decode($response);
    }

    /**
     * Token de sesión, cacheado por comercio y ambiente.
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
        return $this->cacheStore()->lock($cacheKey.':lock', 15)->block(15, function () use ($cacheKey, $baseUrl, $context): string {
            $cached = $this->cacheStore()->get($cacheKey);

            if (is_string($cached) && $cached !== '') {
                return $cached;
            }

            $token = $this->login($baseUrl, $context);

            $ttl = (int) config('cobros.baneco.token_ttl_seconds', 1500);
            $this->cacheStore()->put($cacheKey, $token, max(60, $ttl));

            return $token;
        });
    }

    /**
     * Pide un token nuevo al banco.
     */
    private function login(string $baseUrl, GatewayContext $context): string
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
            $response = Http::baseUrl($baseUrl)
                ->acceptJson()
                ->asJson()
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->post(self::PATH_LOGIN, [
                    'username' => $username,
                    'password' => $this->encrypt($password, $context),
                ]);
        } catch (ConnectionException $exception) {
            throw Unreachable::forDriver('baneco', 'no se pudo autenticar con el banco');
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw AuthFailed::forDriver('baneco');
        }

        $body = $this->decode($response);
        $token = $body['token'] ?? $body['accessToken'] ?? $body['data']['token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw AuthFailed::forDriver('baneco');
        }

        return $token;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function request(string $baseUrl, string $token, string $method, string $path, array $payload): Response
    {
        $request = $this->requestPrototype($baseUrl, $token);

        try {
            return $method === 'GET'
                ? $request->get($path, $payload)
                : $request->post($path, $payload);
        } catch (ConnectionException $exception) {
            // Sin respuesta no se sabe si el banco aplicó la operación: el núcleo
            // debe resolverlo consultando, nunca generando otro QR.
            throw AmbiguousOutcome::forDriver('baneco', 'la conexión se cortó antes de la respuesta');
        }
    }

    private function requestPrototype(string $baseUrl, string $token): PendingRequest
    {
        return Http::baseUrl($baseUrl)
            ->acceptJson()
            ->asJson()
            ->withToken($token)
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT);
    }

    /**
     * Interpreta la respuesta del banco.
     *
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        if ($response->serverError()) {
            throw new AmbiguousOutcome('Baneco respondió '.$response->status().' y no se sabe si aplicó la operación.');
        }

        /** @var array<string, mixed>|null $body */
        $body = $response->json();

        if (! is_array($body)) {
            throw new AmbiguousOutcome('Baneco devolvió una respuesta que no es JSON.');
        }

        $code = $body['responseCode'] ?? $body['code'] ?? null;

        if ($response->failed() || ($code !== null && ! in_array((string) $code, ['0', '1', '9'], true))) {
            throw new BanecoRejected(
                (string) ($code ?? $response->status()),
                (string) ($body['message'] ?? $body['responseMessage'] ?? ''),
            );
        }

        return $body;
    }

    private function tokenCacheKey(string $baseUrl, GatewayContext $context): string
    {
        return 'cobros:baneco:token:'.sha1($baseUrl.'|'.$context->fingerprint());
    }

    private function forgetToken(string $baseUrl, GatewayContext $context): void
    {
        $this->cacheStore()->forget($this->tokenCacheKey($baseUrl, $context));
    }

    private function cacheStore(): CacheRepository
    {
        return $this->cache ?? Cache::store();
    }
}
