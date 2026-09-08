<?php

namespace Database\Seeders;

use App\Models\ApplicationInstance;
use App\Services\InstanceContext;
use Illuminate\Database\Seeder;

class TestSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing')) {
            return;
        }

        ApplicationInstance::query()->firstOrCreate(
            ['singleton_key' => 1],
            [
                'instance_id' => config('health_financing.instance.id'),
                'country_code' => config('health_financing.instance.country_code'),
                'instance_name' => config('health_financing.instance.country_name').' Health Financing Data Hub',
                'default_locale' => 'en',
                'timezone' => 'UTC',
                'currency_code' => 'ETB',
                'installed_at' => now(),
            ],
        );
        app(InstanceContext::class)->hydrateConfig();

        $this->call([
            DatabaseSeeder::class,
            GeographySeeder::class,
            DataSourceSeeder::class,
            ReportingPeriodSeeder::class,
        ]);
    }
}
