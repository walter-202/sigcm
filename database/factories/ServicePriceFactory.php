<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Service;
use App\Models\ServicePrice;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<ServicePrice>
 */
class ServicePriceFactory extends Factory
{
    protected $model = ServicePrice::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'service_id' => Service::factory(),
            'site_id' => null,
            'price' => fake()->randomElement(['150.00', '200.00', '80.50']),
            'currency' => 'BOB',
            'valid_from' => Carbon::today()->subMonth(),
            'valid_to' => null,
        ];
    }

    public function forSite(?int $siteId): static
    {
        return $this->state(fn (): array => ['site_id' => $siteId]);
    }

    public function price(string $amount): static
    {
        return $this->state(fn (): array => ['price' => $amount]);
    }

    /**
     * Vigencia cerrada, útil para históricos.
     */
    public function expired(): static
    {
        return $this->state(fn (): array => [
            'valid_from' => Carbon::today()->subYear(),
            'valid_to' => Carbon::today()->subMonth(),
        ]);
    }
}
