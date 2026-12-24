<?php

declare(strict_types=1);

namespace Walter\Waitlist\Tests\Feature;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Walter\Waitlist\Contracts\SlotAvailabilityChecker;
use Walter\Waitlist\Data\WaitlistJoinRequest;
use Walter\Waitlist\Enums\WaitlistStatus;
use Walter\Waitlist\Events\WaitlistEntryBooked;
use Walter\Waitlist\Events\WaitlistOfferExpired;
use Walter\Waitlist\Events\WaitlistSlotOffered;
use Walter\Waitlist\Exceptions\WaitlistException;
use Walter\Waitlist\Services\WaitlistService;
use Walter\Waitlist\Tests\TestCase;

final class WaitlistServiceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function verifica_el_intervalo_completo_del_primero_y_acota_el_vencimiento_al_inicio(): void
    {
        $start = CarbonImmutable::now()->startOfMinute()->addMinutes(5);
        $end = $start->addHour();
        $checker = new class implements SlotAvailabilityChecker
        {
            public int $freeMinutes = 30;

            public function isAvailable(?int $tenantId, string $resourceKey, CarbonInterface $startsAt, CarbonInterface $endsAt): bool
            {
                return $startsAt->diffInMinutes($endsAt) <= $this->freeMinutes;
            }
        };
        $service = new WaitlistService($checker);
        $service->join(new WaitlistJoinRequest(1, 'doctor:5', $start, $end, 'patient', 77));
        self::assertNull($service->reconcileSlot(1, 'doctor:5', $start, $start->addMinutes(30)));
        $checker->freeMinutes = 60;
        $entry = $service->reconcileSlot(1, 'doctor:5', $start, $end);
        self::assertTrue($entry->offer_expires_at->equalTo($start));
    }

    #[Test]
    public function respeta_orden_fifo_y_prioridad_y_reasigna_al_abandonar(): void
    {
        Event::fake([WaitlistSlotOffered::class]);

        $startsAt = CarbonImmutable::now()->addDays(2)->setTime(9, 0);
        $endsAt = $startsAt->addMinutes(30);
        $service = $this->app->make(WaitlistService::class);

        $first = $service->join(new WaitlistJoinRequest(
            tenantId: 1,
            resourceKey: 'service:10',
            startsAt: $startsAt,
            endsAt: $endsAt,
            subscriberType: 'patient',
            subscriberId: 101,
        ));

        $second = $service->join(new WaitlistJoinRequest(
            tenantId: 1,
            resourceKey: 'service:10',
            startsAt: $startsAt,
            endsAt: $endsAt,
            subscriberType: 'patient',
            subscriberId: 102,
        ));

        $urgent = $service->join(new WaitlistJoinRequest(
            tenantId: 1,
            resourceKey: 'service:10',
            startsAt: $startsAt,
            endsAt: $endsAt,
            subscriberType: 'patient',
            subscriberId: 103,
            priority: 10,
        ));

        // La entrada con mayor prioridad recibe la primera oferta.
        $offered1 = $service->reconcileSlot(1, 'service:10', $startsAt, $endsAt);
        self::assertNotNull($offered1);
        self::assertSame($urgent->getKey(), $offered1->getKey());
        self::assertSame(WaitlistStatus::Offered, $offered1->status);

        // Si abandona su oferta, pasa automáticamente al primero FIFO ($first).
        $service->leave($offered1);
        self::assertSame(WaitlistStatus::Cancelled, $urgent->fresh()->status);
        self::assertSame(WaitlistStatus::Offered, $first->fresh()->status);
        self::assertSame(WaitlistStatus::Waiting, $second->fresh()->status);

        Event::assertDispatched(WaitlistSlotOffered::class, 2);
    }

    #[Test]
    public function impide_duplicados_activos_y_franjas_pasadas(): void
    {
        $service = $this->app->make(WaitlistService::class);
        $startsAt = CarbonImmutable::now()->addDay()->setTime(10, 0);
        $endsAt = $startsAt->addMinutes(30);

        $service->join(new WaitlistJoinRequest(1, 'doctor:5', $startsAt, $endsAt, 'patient', 77));

        try {
            $service->join(new WaitlistJoinRequest(1, 'doctor:5', $startsAt, $endsAt, 'patient', 77));
            self::fail('Debió impedir inscripción duplicada.');
        } catch (WaitlistException $exception) {
            self::assertStringContainsString('inscripción activa', $exception->getMessage());
        }

        // En otra sede sí se permite aislando por tenant.
        $otherSite = $service->join(new WaitlistJoinRequest(2, 'doctor:5', $startsAt, $endsAt, 'patient', 77));
        self::assertSame(2, $otherSite->tenantId());

        $this->expectException(WaitlistException::class);
        $service->join(new WaitlistJoinRequest(
            1,
            'doctor:5',
            CarbonImmutable::now()->subHour(),
            CarbonImmutable::now()->subMinutes(30),
            'patient',
            88,
        ));
    }

    #[Test]
    public function expira_ofertas_vencidas_y_cierra_competidoras_al_reservar(): void
    {
        Event::fake([WaitlistOfferExpired::class, WaitlistSlotOffered::class, WaitlistEntryBooked::class]);

        $available = true;
        $checker = new class($available) implements SlotAvailabilityChecker
        {
            public function __construct(public bool &$available) {}

            public function isAvailable(?int $tenantId, string $resourceKey, CarbonInterface $startsAt, CarbonInterface $endsAt): bool
            {
                return $this->available;
            }
        };

        $service = new WaitlistService($checker);
        $startsAt = CarbonImmutable::now()->addDay()->setTime(14, 0);
        $endsAt = $startsAt->addMinutes(30);

        $e1 = $service->join(new WaitlistJoinRequest(1, 'service:2', $startsAt, $endsAt, 'patient', 1));
        $e2 = $service->join(new WaitlistJoinRequest(1, 'service:2', $startsAt, $endsAt, 'patient', 2));

        $offered = $service->reconcileSlot(1, 'service:2', $startsAt, $endsAt);
        self::assertSame($e1->getKey(), $offered?->getKey());

        // Simulamos vencimiento del TTL de la oferta de e1.
        $e1->forceFill(['offer_expires_at' => CarbonImmutable::now()->subMinute()])->save();

        $summary = $service->processDue();
        self::assertSame(1, $summary['offered']);
        self::assertSame(WaitlistStatus::Expired, $e1->fresh()->status);
        self::assertSame(WaitlistStatus::Offered, $e2->fresh()->status);
        Event::assertDispatched(WaitlistOfferExpired::class, 1);

        // El cupo se reserva por e2 y queda lleno: e2 pasa a Booked.
        $available = false;
        $booked = $service->markBooked(1, 'service:2', $startsAt, $endsAt, 'patient', 2, 'appointment:501');

        self::assertSame(WaitlistStatus::Booked, $booked?->status);
        self::assertSame('appointment:501', $booked?->booked_reference);
        Event::assertDispatched(WaitlistEntryBooked::class, 1);
    }

    #[Test]
    public function comando_artisan_waitlist_process_ejecuta_con_exito(): void
    {
        $this->artisan('waitlist:process')
            ->assertExitCode(0);
    }

    #[Test]
    public function una_lectura_anterior_no_puede_cancelar_una_reserva_confirmada(): void
    {
        $service = $this->app->make(WaitlistService::class);
        $start = CarbonImmutable::now()->addDay()->startOfHour();
        $end = $start->addMinutes(30);
        $entry = $service->join(new WaitlistJoinRequest(1, 'resource:1', $start, $end, 'patient', 12));
        $service->markBooked(1, 'resource:1', $start, $end, 'patient', 12, 'demo-12');
        try {
            $service->leave($entry);
            self::fail('No se puede abandonar una entrada ya reservada.');
        } catch (WaitlistException) {
            self::assertSame(WaitlistStatus::Booked, $entry->refresh()->status);
            self::assertSame('demo-12', $entry->booked_reference);
        }
    }
}
