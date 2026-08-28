<?php

namespace Database\Seeders;

use App\Models\ReportingPeriod;
use Illuminate\Database\Seeder;

class ReportingPeriodSeeder extends Seeder
{
    public function run(): void
    {
        ReportingPeriod::query()->firstOrCreate(
            ['country_code' => config('health_financing.instance.country_code'), 'label' => 'FY 2024/25'],
            [
                'period_id' => (string) str()->uuid(),
                'period_type' => 'fiscal_year',
                'starts_on' => '2024-07-01',
                'ends_on' => '2025-06-30',
                'is_active' => true,
            ],
        );
    }
}
