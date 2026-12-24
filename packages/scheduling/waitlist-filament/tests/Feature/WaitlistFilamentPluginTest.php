<?php

declare(strict_types=1);

namespace Walter\Waitlist\Filament\Tests\Feature;

use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Walter\Waitlist\Data\WaitlistJoinRequest;
use Walter\Waitlist\Enums\WaitlistStatus;
use Walter\Waitlist\Filament\Resources\WaitlistEntries\Pages\ListWaitlistEntries;
use Walter\Waitlist\Filament\Resources\WaitlistEntries\WaitlistEntryResource;
use Walter\Waitlist\Filament\Tests\TestCase;
use Walter\Waitlist\Services\WaitlistService;

final class WaitlistFilamentPluginTest extends TestCase
{
    #[Test]
    public function lista_entradas_y_ejecuta_acciones_reconcile_y_leave(): void
    {
        $this->actingAsAdmin();

        self::assertTrue(Filament::getCurrentPanel()?->hasPlugin('filament-waitlist') ?? false);
        self::assertSame('Agenda', WaitlistEntryResource::getNavigationGroup());

        $starts = CarbonImmutable::now()->addDays(2)->setTime(10, 0);
        $ends = $starts->addMinutes(30);
        $service = $this->app->make(WaitlistService::class);

        $first = $service->join(new WaitlistJoinRequest(1, 'service:4', $starts, $ends, 'patient', 11));
        $second = $service->join(new WaitlistJoinRequest(1, 'service:4', $starts, $ends, 'patient', 12));

        $other = $service->join(new WaitlistJoinRequest(2, 'service:4', $starts, $ends, 'patient', 13));
        self::assertSame('2', WaitlistEntryResource::getNavigationBadge());

        Livewire::test(ListWaitlistEntries::class)
            ->assertSeeHtml('fi-ta-table-stacked-on-mobile')
            ->assertCanNotSeeTableRecords([$other])
            ->assertCanSeeTableRecords([$first, $second])
            ->callTableAction('reconcile', $first)
            ->assertNotified();

        self::assertSame(WaitlistStatus::Offered, $first->fresh()->status);

        Livewire::test(ListWaitlistEntries::class)
            ->callTableAction('leave', $first)
            ->assertNotified();

        self::assertSame(WaitlistStatus::Cancelled, $first->fresh()->status);
        self::assertSame(WaitlistStatus::Offered, $second->fresh()->status);
    }
}
