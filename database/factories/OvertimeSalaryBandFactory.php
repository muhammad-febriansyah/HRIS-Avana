<?php

namespace Database\Factories;

use App\Models\OvertimeSalaryBand;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OvertimeSalaryBand>
 */
class OvertimeSalaryBandFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => fn (): int => Tenant::create([
                'name' => fake()->company(),
                'slug' => Str::slug(fake()->unique()->company()),
            ])->id,
            'min_basic' => fake()->unique()->numberBetween(15, 70) * 100_000,
            'hourly_rate' => fake()->numberBetween(10, 35) * 1_000,
        ];
    }
}
