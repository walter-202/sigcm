<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Engine;

final class TranscriptEvidence
{
    public static function contains(string $transcript, string $value): bool
    {
        $haystack = self::normalize($transcript);
        $needle = self::normalize($value);

        if ($needle === '') {
            return false;
        }

        // Un fragmento de otro número no acredita el documento dictado.
        if (ctype_digit($needle)) {
            $digits = preg_replace('/(?<=\d)[\s.-]+(?=\d)/u', '', $transcript);

            return $digits !== null && preg_match('/(?<!\d)'.$needle.'(?!\d)/u', $digits) === 1;
        }

        return str_contains($haystack, $needle);
    }

    public static function normalize(string $value): string
    {
        $value = mb_strtolower($value);
        $value = str_replace(['á', 'é', 'í', 'ó', 'ú', 'ü', 'ñ'], ['a', 'e', 'i', 'o', 'u', 'u', 'n'], $value);

        return (string) preg_replace('/[^a-z0-9]+/u', '', $value);
    }
}
