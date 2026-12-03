<?php

namespace Database\Factories;

use App\Models\AbsencePenaltyRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AbsencePenaltyRule>
 */
class AbsencePenaltyRuleFactory extends Factory
{
    /**
     * Define the model's default state: Rp50.000 for every Alpa day, for everyone.
     * The caller supplies `tenant_id`; tenants have no factory.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'min_days' => 1,
            'max_days' => null,
            'mode' => AbsencePenaltyRule::MODE_PER_DAY,
            'amount' => 50_000,
            'replaces_proration' => true,
            'is_active' => true,
        ];
    }

    /**
     * A band charged once for the period rather than per Alpa day.
     */
    public function perPeriod(): static
    {
        return $this->state(fn (): array => ['mode' => AbsencePenaltyRule::MODE_PER_PERIOD]);
    }
}
