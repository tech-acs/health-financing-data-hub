<?php

namespace Database\Factories;

use App\Models\IndicatorContract;
use App\Models\IndicatorContractDependency;
use App\Models\ReferenceInput;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<IndicatorContractDependency>
 */
class IndicatorContractDependencyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'indicator_contract_id' => IndicatorContract::factory(),
            'sha_account_id' => null,
            'reference_input_id' => ReferenceInput::factory(),
            'dependency_type' => 'reference_input',
            'dependency_role' => 'denominator',
            'version_snapshot' => 'reference-v1',
            'required' => true,
            'lineage' => ['pinned' => true],
        ];
    }
}
