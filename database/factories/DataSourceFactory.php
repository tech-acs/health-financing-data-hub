<?php

namespace Database\Factories;

use App\Models\DataSource;
use App\Models\SourceOwner;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DataSource>
 */
class DataSourceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'data_source_id' => (string) Str::uuid(),
            'source_owner_id' => SourceOwner::factory(),
            'country_code' => config('health_financing.instance.country_code'),
            'code' => 'IFMIS',
            'name' => 'Integrated Financial Management Information System',
            'type' => 'operational_system',
            'description' => 'Government financial management source system.',
            'status' => 'ACTIVE',
            'contact' => 'health-financing@example.test',
            'provenance_uri' => 'https://example.test/data-sources/ifmis',
        ];
    }
}
