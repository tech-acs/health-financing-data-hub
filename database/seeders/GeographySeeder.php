<?php

namespace Database\Seeders;

use App\Models\Geography;
use App\Services\CountryCatalog;
use Illuminate\Database\Seeder;

class GeographySeeder extends Seeder
{
    public function run(): void
    {
        Geography::query()->firstOrCreate(
            ['country_code' => config('health_financing.instance.country_code'), 'code' => 'national'],
            ['name' => CountryCatalog::name(config('health_financing.instance.country_code')), 'level' => 'national', 'is_active' => true],
        );
    }
}
