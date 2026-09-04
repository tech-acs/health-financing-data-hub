<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class SampleSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $this->call([
            DatabaseSeeder::class,
            DemoAdministratorSeeder::class,
            GeographySeeder::class,
            DataSourceSeeder::class,
            ReportingPeriodSeeder::class,
            ReferenceInputSeeder::class,
            SourceIngestionPipelineSeeder::class,
            DemoPresentationSeeder::class,
        ]);
    }
}
