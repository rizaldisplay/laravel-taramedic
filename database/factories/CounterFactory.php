<?php

namespace Database\Factories;

use App\Enums\Masterdata\Loket\TipeLoket;
use App\Models\Counter;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Counter>
 */
class CounterFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->lexify('L?')),
            'name' => 'Loket Uji '.fake()->unique()->numberBetween(1, 999),
            'tipe' => TipeLoket::Pendaftaran,
            'sort_order' => 0,
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
