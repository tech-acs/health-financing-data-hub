<?php

namespace Database\Seeders;

use App\Models\ApplicationInstance;
use App\Services\InstanceContext;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (app()->environment('testing') && ! ApplicationInstance::query()->exists()) {
            ApplicationInstance::create([
                'instance_id' => config('health_financing.instance.id'),
                'country_code' => config('health_financing.instance.country_code'),
                'instance_name' => config('health_financing.instance.country_name').' Health Financing Data Hub',
                'default_locale' => 'en',
                'timezone' => 'UTC',
                'currency_code' => 'ETB',
                'installed_at' => now(),
            ]);
        }

        app(InstanceContext::class)->hydrateConfig();

        $this->call([
            ApplicationRolesAndPermissionsSeeder::class,
            PresentationModuleSeeder::class,
            SourceOwnerTypeSeeder::class,
            DataSourceSeeder::class,
            ReportingPeriodSeeder::class,
            DomainConceptSeeder::class,
            GeographySeeder::class,
            IchaCodeListSeeder::class,
            DiseaseClassificationSeeder::class,
            ReferenceInputSeeder::class,
            IndicatorContractPresetSeeder::class,

            DataSourceSeeder::class,
            ReferenceInputSeeder::class,
        ]);
    }
}
