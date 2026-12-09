<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Only structural data. No demonstration or simulated monitoring data is seeded.
        $this->call(RolesAndPermissionsSeeder::class);
    }
}
