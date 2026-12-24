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

        return str_contains($haystack, $needle);
    }

    public static function normalize(string $value): string
    {
        $value = mb_strtolower($value);
        $value = str_replace(['á', 'é', 'í', 'ó', 'ú', 'ü', 'ñ'], ['a', 'e', 'i', 'o', 'u', 'u', 'n'], $value);

        return (string) preg_replace('/[^a-z0-9]+/u', '', $value);
    }
}
