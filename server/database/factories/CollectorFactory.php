<?php

namespace Database\Factories;

use App\Models\Collector;
use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Collector>
 */
class CollectorFactory extends Factory
{
    protected $model = Collector::class;

    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'site_id' => Site::factory(),
            'customer_id' => fn (array $attributes) => Site::find($attributes['site_id'])->customer_id,
            'name' => 'collector-'.fake()->unique()->numberBetween(1, 9999),
            'status' => 'pending',
            'connectivity' => 'unknown',
        ];
    }

    public function active(): static
    {
        return $this->state(fn () => ['status' => 'active', 'registered_at' => now()]);
    }
}
