<?php

declare(strict_types=1);

namespace Walter\Cobros\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;

/**
 * Gestiona las llaves de cifrado para rotar `APP_KEY`.
 *
 * El cast `encrypted:array` usa la llave activa. Para rotar hace falta
 * descifrar con la anterior y cifrar con la nueva, que es lo que resuelve esta
 * clase: construye dos {@see Encrypter} explícitos a partir de las llaves
 * `--from`/`--to` (o de `APP_PREVIOUS_KEYS`/`APP_KEY`).
 */
final class CredentialCipher
{
    public const string CIPHER = 'AES-256-CBC';

    /**
     * Descifra un payload con la llave indicada, probando también las llaves
     * previas de `APP_PREVIOUS_KEYS` (separadas por coma).
     *
     * @return array{0: string, 1: Encrypter} Texto plano y llave que funcionó.
     */
    public static function decryptWith(mixed $payload, ?string $key): array
    {
        $plain = self::decodePayload($payload);

        foreach (self::candidateKeys($key) as $candidate) {
            try {
                $encrypter = new Encrypter(self::normalizeKey($candidate), self::CIPHER);

                return [$encrypter->decrypt($plain, false), $encrypter];
            } catch (DecryptException) {
                continue;
            }
        }

        throw new DecryptException('Ninguna de las llaves indicadas puede descifrar el payload de credenciales.');
    }

    /**
     * Cifra texto plano con la llave indicada.
     */
    public static function encryptWith(string $plain, ?string $key): string
    {
        $candidate = $key !== null && $key !== '' ? $key : (string) config('app.key');

        return (new Encrypter(self::normalizeKey($candidate), self::CIPHER))->encrypt($plain, false);
    }

    /**
     * Llave activa (`APP_KEY`) como valor de configuración de Laravel.
     */
    public static function activeKey(): string
    {
        return (string) config('app.key');
    }

    /**
     * Llaves candidatas para descifrar: la indicada y, si no basta, las de
     * `APP_PREVIOUS_KEYS`.
     *
     * @return list<string>
     */
    private static function candidateKeys(?string $key): array
    {
        $keys = [];

        if ($key !== null && $key !== '') {
            $keys[] = $key;
        }

        /** @var mixed $previous */
        $previous = config('app.previous_keys', '');

        $candidates = is_array($previous)
            ? $previous
            : explode(',', (string) $previous);

        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);

            if ($candidate !== '') {
                $keys[] = $candidate;
            }
        }

        if ($keys === []) {
            $keys[] = self::activeKey();
        }

        return array_values(array_unique($keys));
    }

    /**
     * Normaliza una llave a binario.
     *
     * Acepta `base64:…` (formato de `APP_KEY`) y, por comodidad en la CLI, el
     * base64 suelto: si el valor tiene pinta de base64 de 32 bytes se decodifica;
     * si ya son 32 bytes binarios se usa tal cual.
     */
    private static function normalizeKey(string $key): string
    {
        $key = trim($key);

        $base64 = str_starts_with($key, 'base64:') ? substr($key, 7) : $key;

        $decoded = base64_decode($base64, true);

        if ($decoded !== false && strlen($decoded) === 32) {
            return $decoded;
        }

        if (strlen($key) === 32) {
            return $key;
        }

        throw new \InvalidArgumentException('La llave debe ser base64 de 32 bytes (formato APP_KEY).');
    }

    /**
     * El cast guarda el payload como string cifrado; si llega un arreglo (ya
     * descifrado por el cast) se vuelve a serializar a JSON.
     */
    private static function decodePayload(mixed $payload): string
    {
        if (is_array($payload)) {
            return json_encode($payload, JSON_THROW_ON_ERROR);
        }

        return (string) $payload;
    }
}
