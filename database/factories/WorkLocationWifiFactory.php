<?php

namespace Database\Factories;

use App\Models\WorkLocationWifi;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Callers pass `tenant_id` and `work_location_id`; there is no WorkLocation
 * factory to build one from.
 *
 * @extends Factory<WorkLocationWifi>
 */
class WorkLocationWifiFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ssid' => 'Kantor-'.fake()->word(),
            'bssid' => strtolower(fake()->macAddress()),
            'public_ip' => fake()->ipv4(),
            'status' => 'active',
        ];
    }

    /** Matches by public IP only, as a network registered from the web. */
    public function ipOnly(string $ip): static
    {
        return $this->state(fn (): array => ['bssid' => null, 'public_ip' => $ip]);
    }

    /** Matches by router BSSID only, as a network registered from the app. */
    public function bssidOnly(string $bssid): static
    {
        return $this->state(fn (): array => ['bssid' => $bssid, 'public_ip' => null]);
    }
}
