<?php

namespace Database\Factories;

use App\Models\Firewall;
use App\Models\Gateway;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Gateway>
 */
class GatewayFactory extends Factory
{
    protected $model = Gateway::class;

    public function definition(): array
    {
        return [
            'firewall_id' => Firewall::factory(),
            'uuid' => (string) Str::uuid(),
            'name' => 'WAN'.fake()->unique()->numberBetween(1, 9999).'_DHCP',
            'address_family' => 'inet',
            'gateway_ip' => fake()->unique()->ipv4(),
            'monitor_ip' => '192.0.2.53',
            'priority' => 10,
            'state' => 'online',
            'present_in_config' => true,
            'is_default_candidate' => true,
        ];
    }
}
