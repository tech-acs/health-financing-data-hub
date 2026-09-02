<?php

namespace Database\Factories;

use App\Enums\GeographyImportStatus;
use App\Models\GeographyImport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GeographyImport>
 */
class GeographyImportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'country_code' => config('health_financing.instance.country_code'),
            'submitted_by_user_id' => User::factory(),
            'storage_disk' => 'local',
            'file_path' => 'geography-imports/'.fake()->uuid().'.csv',
            'original_filename' => 'geographies.csv',
            'column_mapping' => ['region' => ['code' => 'region_code', 'name' => 'region_name']],
            'status' => GeographyImportStatus::Queued,
        ];
    }
}
