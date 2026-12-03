<?php

declare(strict_types=1);

namespace Walter\Cobros\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Exceptions\Rejected;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Money;
use Walter\Cobros\Support\ChargeFlow;
use Walter\Cobros\Support\FakeGateway;
use Walter\Cobros\Support\GatewayThrottle;
use Walter\Cobros\Tests\TestCase;

final class ThrottleTest extends TestCase
{
    use RefreshDatabase;

    private FakeGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = app(FakeGateway::class);
        RateLimiter::clear('cobros:gateway:fake:1');
    }

    private function charge(): Charge
    {
        return Charge::query()->create([
            'status' => ChargeState::Open,
            'amount_cents' => Money::ofDecimal('10.00')->cents,
            'currency' => 'BOB',
            'concept' => 'Consulta',
            'site_id' => 1,
        ]);
    }

    public function test_la_llamada_al_banco_se_limita_por_driver_y_tenant(): void
    {
        config(['cobros.rate_limit.max_attempts' => 2, 'cobros.rate_limit.decay_seconds' => 60]);

        $charge = $this->charge();

        $charge->payWithQr();
        $this->charge()->payWithQr();

        // El tercer intento del mismo driver+sede se rechaza sin llegar al banco.
        $this->expectException(Rejected::class);

        $this->charge()->payWithQr();
    }

    public function test_el_limite_es_independiente_por_tenant(): void
    {
        config(['cobros.rate_limit.max_attempts' => 1, 'cobros.rate_limit.decay_seconds' => 60]);

        $this->charge()->payWithQr();

        // Otra sede tiene su propia cuota.
        $other = Charge::query()->create([
            'status' => ChargeState::Open,
            'amount_cents' => 1000,
            'currency' => 'BOB',
            'concept' => 'Consulta',
            'site_id' => 2,
        ]);

        $other->payWithQr();

        $this->assertSame(1, $this->gateway->createdRequests() !== [] ? 1 : 0);
    }

    public function test_la_anulacion_tambien_consume_cuota(): void
    {
        config(['cobros.rate_limit.max_attempts' => 2, 'cobros.rate_limit.decay_seconds' => 60]);

        $charge = $this->charge();
        $payment = $charge->payWithQr(); // 1 llamada (crear)

        // La anulación es la 2.ª: dentro del límite.
        app(ChargeFlow::class)->cancelIfPossible($payment->refresh());

        // La 3.ª (consulta o nueva llamada) ya se rechaza.
        $this->expectException(Rejected::class);

        $this->gateway->willPayAfter(0);
        app(ChargeFlow::class)->poll($payment->refresh());
    }

    public function test_el_healthcheck_del_doctor_no_consume_cuota_si_faltan_credenciales(): void
    {
        config(['cobros.rate_limit.max_attempts' => 5, 'cobros.rate_limit.decay_seconds' => 60]);

        RateLimiter::clear('cobros:gateway:fake:global');

        $throttle = app(GatewayThrottle::class);
        $before = $throttle->remaining('fake', null);

        $this->artisan('cobros:doctor')->assertFailed();

        // Sin credenciales no se llama al banco: la cuota no se gasta.
        $this->assertSame($before, $throttle->remaining('fake', null));
    }

    public function test_el_throttle_expone_intentos_restantes_y_se_puede_limpiar(): void
    {
        config(['cobros.rate_limit.max_attempts' => 5, 'cobros.rate_limit.decay_seconds' => 60]);

        $throttle = app(GatewayThrottle::class);

        $throttle->hit('fake', 9);
        $throttle->hit('fake', 9);

        $this->assertSame(3, $throttle->remaining('fake', 9));

        $throttle->clear('fake', 9);

        $this->assertSame(5, $throttle->remaining('fake', 9));
    }
}
