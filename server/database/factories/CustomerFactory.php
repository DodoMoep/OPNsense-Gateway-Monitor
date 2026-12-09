<?php

namespace Database\Factories;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Customer>
 */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'customer_number' => 'C'.fake()->unique()->numerify('#####'),
            'status' => 'active',
            'timezone' => 'Europe/Berlin',
            'notifications_enabled' => true,
        ];
    }
}
