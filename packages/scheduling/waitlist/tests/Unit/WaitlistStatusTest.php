<?php

declare(strict_types=1);

namespace Walter\Waitlist\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use Walter\Waitlist\Enums\WaitlistStatus;
use Walter\Waitlist\Tests\TestCase;

final class WaitlistStatusTest extends TestCase
{
    #[Test]
    public function clasifica_estados_activos_y_etiquetas_en_espanol(): void
    {
        self::assertTrue(WaitlistStatus::Waiting->isActive());
        self::assertTrue(WaitlistStatus::Offered->isActive());
        self::assertFalse(WaitlistStatus::Booked->isActive());
        self::assertFalse(WaitlistStatus::Expired->canLeave());
        self::assertFalse(WaitlistStatus::Cancelled->canLeave());
        self::assertSame(['waiting', 'offered'], WaitlistStatus::activeValues());
        self::assertSame('Cupo ofrecido', WaitlistStatus::Offered->label());
    }
}
