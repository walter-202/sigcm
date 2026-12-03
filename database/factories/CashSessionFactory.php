<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CashSession;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CashSession>
 */
class CashSessionFactory extends Factory
{
    protected $model = CashSession::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'site_id' => Site::factory(),
            'status' => CashSession::STATUS_OPEN,
            'opened_at' => now()->subHours(2),
            'opening_cents' => 0,
        ];
    }

    public function closed(): static
    {
        return $this->state(fn (): array => [
            'status' => CashSession::STATUS_CLOSED,
            'closed_at' => now(),
        ]);
    }

    public function withOpening(int $cents): static
    {
        return $this->state(fn (): array => ['opening_cents' => $cents]);
    }
}
