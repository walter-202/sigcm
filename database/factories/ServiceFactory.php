<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Service;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Service>
 */
class ServiceFactory extends Factory
{
    protected $model = Service::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Consulta de '.fake()->unique()->word(),
            'specialty' => fake()->randomElement(['Medicina Interna', 'Cardiología', 'Pediatría']),
            'duration_minutes' => fake()->randomElement([30, 45]),
            'description' => null,
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }

    public function de45Minutos(): static
    {
        return $this->state(fn (): array => ['duration_minutes' => 45]);
    }
}
