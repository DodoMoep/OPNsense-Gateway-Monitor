<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Site>
 */
class SiteFactory extends Factory
{
    protected $model = Site::class;

    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'name' => fake()->city(),
            'code' => strtoupper(fake()->unique()->lexify('???')),
            'timezone' => 'Europe/Berlin',
            'status' => 'active',
        ];
    }
}
