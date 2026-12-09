<?php

namespace Database\Factories;

use App\Models\Firewall;
use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Firewall>
 */
class FirewallFactory extends Factory
{
    protected $model = Firewall::class;

    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'customer_id' => fn (array $attributes) => Site::find($attributes['site_id'])->customer_id,
            'name' => 'fw-'.fake()->unique()->numberBetween(1, 99999),
            'base_url' => 'https://192.0.2.10',
            'api_key' => 'test-key',
            'api_secret' => 'test-secret',
            'monitoring_mode' => Firewall::MODE_DIRECT,
            'verify_tls' => true,
            'timeout_seconds' => 5,
            'timezone' => 'Europe/Berlin',
            'is_enabled' => true,
        ];
    }

    public function collector(int $collectorId): static
    {
        return $this->state(fn () => ['monitoring_mode' => Firewall::MODE_COLLECTOR, 'collector_id' => $collectorId]);
    }
}
