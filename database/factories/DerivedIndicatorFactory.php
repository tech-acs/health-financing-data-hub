<?php

namespace Database\Factories;

use App\Enums\DerivedIndicatorQualityStatus;
use App\Models\DerivedIndicator;
use App\Models\Geography;
use App\Models\IndicatorContract;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DerivedIndicator>
 */
class DerivedIndicatorFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'derived_indicator_id' => (string) Str::uuid(),
            'country_code' => config('health_financing.instance.country_code'),
            'indicator_contract_id' => IndicatorContract::factory(),
            'contract_version' => 'indicator-v1',
            'code' => 'CHE_GDP',
            'result_version' => 'derived-v1',
            'period' => '2024',
            'geography' => 'national',
            'geography_id' => fn () => Geography::query()->where('code', 'national')->value('id'),
            'disease_code' => null,
            'disease_classification_version' => null,
            'value' => 25.123456789,
            'unrounded_value' => '25.123456789',
            'display_value' => 25.12,
            'display_precision' => 2,
            'unit' => 'PERCENT',
            'data_type' => 'REPORTED',
            'is_restricted' => false,
            'restricted_artifact_type' => null,
            'restricted_artifact_id' => null,
            'numerator_value' => 250,
            'numerator_unit' => 'ETB',
            'denominator_value' => 1000,
            'denominator_unit' => 'ETB',
            'quality_status' => DerivedIndicatorQualityStatus::Pass,
            'limitations' => [],
            'lineage' => ['contract_version' => 'indicator-v1'],
            'dependency_manifest' => [],
            'calculation_method' => 'Test calculation.',
            'calculated_by_user_id' => User::factory(),
        ];
    }
}
