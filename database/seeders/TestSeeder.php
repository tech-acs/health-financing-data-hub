<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class TestSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing')) {
            return;
        }

        $this->call([
            DatabaseSeeder::class,
            GeographySeeder::class,
            DataSourceSeeder::class,
            ReportingPeriodSeeder::class,
        ]);
    }
}
