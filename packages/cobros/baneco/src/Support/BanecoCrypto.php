<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Support;

use InvalidArgumentException;
use RuntimeException;

/**
 * Cifrado AES que exige Baneco para el material sensible del QR.
 *
 * El banco entrega una `aes_key` en hexadecimal por comercio y espera los
 * campos cifrados con AES-256-CBC, IV aleatorio y PKCS#7. El resultado viaja
 * como `base64(iv || ciphertext)`, que es lo que documenta el PDF de QR Simple
 * y lo que el banco descifra del otro lado.
 *
 * El vector de prueba del PDF se reproduce en `BanecoCryptoTest`: si el banco
 * cambia el formato, esa prueba falla antes que la integración real.
 */
final class BanecoCrypto
{
    public const string CIPHER = 'aes-256-cbc';

    public const int KEY_BYTES = 32;

    private readonly string $key;

    public function __construct(string $hexKey)
    {
        $normalized = strtolower(trim($hexKey));

        if (preg_match('/^[0-9a-f]{64}$/', $normalized) !== 1) {
            throw new InvalidArgumentException(
                'La aes_key de Baneco debe ser hexadecimal de 64 caracteres (32 bytes).'
            );
        }

        $this->key = (string) hex2bin($normalized);
    }

    /**
     * Cifra un valor y devuelve `base64(iv || ciphertext)`.
     */
    public function encrypt(string $plaintext): string
    {
        $ivLength = (int) openssl_cipher_iv_length(self::CIPHER);
        $iv = random_bytes($ivLength);

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
        );

        if ($ciphertext === false) {
            throw new RuntimeException('No se pudo cifrar el dato para Baneco.');
        }

        return base64_encode($iv.$ciphertext);
    }

    /**
     * Cifra con un IV explícito. Solo para pruebas de vectores conocidos: en
     * producción el IV siempre es aleatorio.
     */
    public function encryptWithIv(string $plaintext, string $iv): string
    {
        $ivLength = (int) openssl_cipher_iv_length(self::CIPHER);

        if (strlen($iv) !== $ivLength) {
            throw new InvalidArgumentException("El IV debe tener {$ivLength} bytes.");
        }

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
        );

        if ($ciphertext === false) {
            throw new RuntimeException('No se pudo cifrar el dato para Baneco.');
        }

        return base64_encode($iv.$ciphertext);
    }

    /**
     * Descifra `base64(iv || ciphertext)`; útil para pruebas y diagnóstico.
     */
    public function decrypt(string $payload): string
    {
        $raw = base64_decode($payload, true);

        if ($raw === false) {
            throw new InvalidArgumentException('El dato cifrado de Baneco no es base64 válido.');
        }

        $ivLength = (int) openssl_cipher_iv_length(self::CIPHER);

        if (strlen($raw) <= $ivLength) {
            throw new InvalidArgumentException('El dato cifrado de Baneco es demasiado corto.');
        }

        $iv = substr($raw, 0, $ivLength);
        $ciphertext = substr($raw, $ivLength);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
        );

        if ($plaintext === false) {
            throw new InvalidArgumentException('No se pudo descifrar el dato de Baneco con esta aes_key.');
        }

        return $plaintext;
    }
}
