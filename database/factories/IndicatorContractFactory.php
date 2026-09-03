<?php

namespace Database\Factories;

use App\Enums\IndicatorContractStatus;
use App\Models\IndicatorContract;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<IndicatorContract>
 */
class IndicatorContractFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'contract_id' => (string) Str::uuid(),
            'country_code' => config('health_financing.instance.country_code'),
            'code' => 'CHE_GDP',
            'version' => 'indicator-v1',
            'title' => 'Current health expenditure as % of GDP',
            'domain' => 'fiscal-space',
            'definition' => 'Current health expenditure divided by gross domestic product.',
            'numerator' => 'Approved SHA current health expenditure account.',
            'denominator' => 'Approved GDP reference input.',
            'unit' => 'PERCENT',
            'period' => 'annual',
            'disease_applicability' => 'none',
            'disease_classification_version' => null,
            'disease_aggregation' => null,
            'disease_scope' => null,
            'geography_applicability' => 'national_only',
            'geography_levels' => null,
            'geography_aggregation' => null,
            'source_path' => 'WHO GHED plus national SHA account',
            'calculation_method' => 'Divide the unrounded numerator by the approved denominator and multiply by 100.',
            'quality_rules' => ['requires_approved_sha_account' => true, 'requires_approved_reference' => true],
            'limitations' => ['impact' => 'Reference vintage may differ from the account period.', 'evidence_status' => 'not_assessed'],
            'status' => IndicatorContractStatus::Draft,
            'created_by_user_id' => User::factory(),
        ];
    }
}
