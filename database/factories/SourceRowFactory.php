<?php

namespace Database\Factories;

use App\Enums\SourceRowStatus;
use App\Models\SourceRow;
use App\Models\StagedSource;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SourceRow>
 */
class SourceRowFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'source_row_id' => (string) Str::uuid(),
            'staged_source_id' => StagedSource::factory(),
            'mapping_rule_id' => null,
            'country_code' => config('health_financing.instance.country_code'),
            'concept' => 'total_health_expenditure',
            'source_code' => 'MED-001',
            'source_label' => 'Hospital medicines',
            'value' => 10000000,
            'unit' => 'ETB',
            'period' => '2024',
            'geography' => 'national',
            'grain' => 'national_total',
            'status' => SourceRowStatus::Unmapped,
            'unmatched_reason' => null,
            'payload_locator' => '/records/0',
            'raw_payload' => ['source_label' => 'Hospital medicines', 'value' => 10000000],
            'created_by_user_id' => User::factory(),
        ];
    }
}
