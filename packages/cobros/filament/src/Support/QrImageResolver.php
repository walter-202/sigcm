<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Support;

use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * Resuelve la imagen del QR que pinta el modal de cobro.
 *
 * El modal siempre necesita un `src` que el navegador pueda decodificar sin
 * red. Los drivers no son fiables en ese punto: Baneco devuelve un PNG en
 * base64 (`qrImage`) y el banco de pruebas devolvía una URL muerta. Aquí se
 * normaliza todo, en este orden:
 *
 * 1. `qr_image_url` que ya es un `data:image/…;base64,…`.
 * 2. `qr_payload` que es un PNG en base64 (empieza por `iVBOR`) o un `data:`
 *    URI (defiende contra drivers que meten la imagen en el payload).
 * 3. `qr_payload` de texto (EMV, referencia, URL): se **genera** el PNG aquí
 *    con `chillerlan/php-qrcode` (ya instalado por Filament) y se devuelve como
 *    data URI.
 * 4. Cualquier otra cosa: `null`, para que la vista muestre el aviso de espera
 *    en lugar de un icono roto.
 *
 * El PNG se valida con `getimagesizefromstring` antes de usarlo: una cadena que
 * parece base64 pero no es una imagen no llega al `<img>`.
 */
final class QrImageResolver
{
    /**
     * Resuelve el `src` del QR a partir de los metadatos del pago.
     */
    public static function resolve(?string $qrImageUrl, ?string $qrPayload): ?string
    {
        $imageUrl = is_string($qrImageUrl) ? trim($qrImageUrl) : '';
        $payload = is_string($qrPayload) ? trim($qrPayload) : '';

        // 1) Una imagen ya embebida.
        if (self::isDataImage($imageUrl) && self::isDecodablePng($imageUrl)) {
            return $imageUrl;
        }

        // 2) El payload trae la imagen (mapeo antiguo de Baneco o de otro driver).
        if ($payload !== '' && self::isDataImage($payload) && self::isDecodablePng($payload)) {
            return $payload;
        }

        if (self::isBase64Png($payload)) {
            $dataUri = 'data:image/png;base64,'.$payload;

            if (self::isDecodablePng($dataUri)) {
                return $dataUri;
            }
        }

        // 3) Texto (EMV, referencia, deep link): el QR se genera en el servidor.
        if ($payload !== '' && ! self::looksLikeBinary($payload)) {
            $generated = self::generate($payload);

            if ($generated !== null) {
                return $generated;
            }
        }

        // 4) URLs a hosts que no sirven el archivo (p. ej. `fake.invalid`) o
        //    cualquier valor no verificable: mejor el aviso que un icono roto.
        return null;
    }

    /**
     * Genera un PNG de QR (data URI) para un texto.
     */
    public static function generate(string $text): ?string
    {
        if (trim($text) === '' || ! class_exists(QRCode::class)) {
            return null;
        }

        try {
            $options = new QROptions([
                'outputType' => QROutputInterface::GDIMAGE_PNG,
                'outputBase64' => true,
                'scale' => 6,
                'quietzoneSize' => 2,
                'eccLevel' => QRCode::ECC_M,
            ]);

            $result = (new QRCode($options))->render($text);
        } catch (\Throwable) {
            return null;
        }

        if (! is_string($result) || $result === '') {
            return null;
        }

        $dataUri = str_starts_with($result, 'data:')
            ? $result
            : 'data:image/png;base64,'.$result;

        return self::isDecodablePng($dataUri) ? $dataUri : null;
    }

    /**
     * ¿Es un `data:` URI de imagen?
     */
    public static function isDataImage(?string $value): bool
    {
        return is_string($value) && preg_match('#^data:image/[a-z0-9.+-]+;base64,#i', $value) === 1;
    }

    /**
     * ¿El data URI contiene un PNG válido (cabecera + tamaño)?
     */
    public static function isDecodablePng(?string $dataUri): bool
    {
        if (! self::isDataImage($dataUri)) {
            return false;
        }

        $encoded = substr((string) $dataUri, (int) strpos((string) $dataUri, ',') + 1);
        $binary = base64_decode($encoded, true);

        if ($binary === false || $binary === '') {
            return false;
        }

        $info = @getimagesizefromstring($binary);

        return is_array($info)
            && ($info[2] ?? null) === IMAGETYPE_PNG
            && ($info[0] ?? 0) > 0
            && ($info[1] ?? 0) > 0;
    }

    /**
     * ¿La cadena es un PNG en base64 sin el prefijo `data:`?
     */
    public static function isBase64Png(?string $value): bool
    {
        if (! is_string($value) || ! str_starts_with($value, 'iVBOR')) {
            return false;
        }

        $binary = base64_decode($value, true);

        if ($binary === false) {
            return false;
        }

        $info = @getimagesizefromstring($binary);

        return is_array($info) && ($info[2] ?? null) === IMAGETYPE_PNG;
    }

    /**
     * ¿La cadena parece binario (para no intentar generar un QR de ella)?
     */
    private static function looksLikeBinary(string $value): bool
    {
        // Un texto de QR es ASCII/UTF-8 imprimible; un blob base64 sin ser PNG
        // válido tampoco debe acabar como contenido del QR.
        return preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', $value) === 1;
    }
}
