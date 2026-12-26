<?php

declare(strict_types=1);

namespace Walter\Waitlist\Filament\Tests\Feature;

use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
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

        $page = Livewire::test(ListWaitlistEntries::class)
            ->assertSeeHtml('fi-ta-table-stacked-on-mobile')
            ->assertCanNotSeeTableRecords([$other])
            ->assertCanSeeTableRecords([$first, $second])
            ->callTableAction('reconcile', $first)
            ->assertNotified();

        self::assertSame(WaitlistStatus::Offered, $first->fresh()->status);
        self::assertSame('1', $page->instance()->getCachedTabs()['offered']->getBadge());
        self::assertSame('1', $page->instance()->getCachedTabs()['waiting']->getBadge());

        Livewire::test(ListWaitlistEntries::class)
            ->callTableAction('leave', $first)
            ->assertNotified();

        self::assertSame(WaitlistStatus::Cancelled, $first->fresh()->status);
        self::assertSame(WaitlistStatus::Offered, $second->fresh()->status);
    }

    #[Test]
    public function agrupa_los_totales_por_sede_y_prioriza_las_ofertas_que_vencen_antes(): void
    {
        $this->actingAsAdmin();
        $this->travelTo(now()->startOfMinute());
        $service = $this->app->make(WaitlistService::class);
        $start = CarbonImmutable::now()->addDay()->setTime(10, 0);
        $end = $start->addMinutes(30);
        $entries = [];
        foreach (['waiting', 'offered', 'offered', 'booked', 'expired', 'cancelled'] as $i => $state) {
            $entry = $service->join(new WaitlistJoinRequest(1, 'service:4', $start->addHours($i), $end->addHours($i), 'patient', 11));
            $entry->update(['status' => $state, 'offer_expires_at' => $state === 'offered' ? now()->addMinutes($i === 1 ? 8 : 2) : null]);
            $entries[] = $entry;
        }
        $other = $service->join(new WaitlistJoinRequest(2, 'service:4', $start, $end, 'patient', 14));

        DB::enableQueryLog();
        try {
            $page = Livewire::test(ListWaitlistEntries::class)
                ->assertSet('activeTab', 'all')
                ->assertCanSeeTableRecords($entries)
                ->assertCanNotSeeTableRecords([$other]);
            $tabs = $page->instance()->getCachedTabs();
            self::assertSame(['all' => '6', 'offered' => '2', 'waiting' => '1', 'booked' => '1', 'expired' => '1', 'cancelled' => '1'],
                array_map(fn ($tab) => $tab->getBadge(), $tabs));
            self::assertCount(1, array_filter(DB::getQueryLog(), fn ($item) => str_contains(strtolower($item['query']), 'group by')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        self::assertArrayNotHasKey('status', $page->instance()->getTable()->getFilters());
        $page->set('activeTab', 'offered')
            ->assertCanSeeTableRecords([$entries[2], $entries[1]], inOrder: true)
            ->assertCountTableRecords(2)->assertSee('Quedan 2 min')->assertSee('Quedan 8 min');
        $this->travel(2)->minutes();
        $page->call('$refresh')->assertSee('Oferta vencida')->assertSee('Quedan 6 min');
        foreach (['waiting' => 0, 'booked' => 3, 'expired' => 4, 'cancelled' => 5] as $tab => $index) {
            $page->set('activeTab', $tab)->assertCountTableRecords(1)->assertCanSeeTableRecords([$entries[$index]]);
        }
    }
}
