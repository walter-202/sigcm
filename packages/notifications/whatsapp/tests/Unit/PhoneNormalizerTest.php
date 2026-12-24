<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use Walter\WhatsApp\Support\PhoneNormalizer;
use Walter\WhatsApp\Tests\TestCase;

final class PhoneNormalizerTest extends TestCase
{
    #[Test]
    public function normaliza_celulares_bolivianos_e_internacionales(): void
    {
        self::assertSame('59170123456', PhoneNormalizer::normalize('7012-3456'));
        self::assertSame('59169876543', PhoneNormalizer::normalize('69876543'));
        self::assertSame('59170123456', PhoneNormalizer::normalize('+591 7012 3456'));
        self::assertSame('59170123456', PhoneNormalizer::normalize('0059170123456'));
        self::assertSame('14155550199', PhoneNormalizer::normalize('+1 (415) 555-0199'));
        self::assertNull(PhoneNormalizer::normalize('123'));
        self::assertNull(PhoneNormalizer::normalize(''));
    }
}
