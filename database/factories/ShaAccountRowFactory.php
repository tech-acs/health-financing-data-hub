<?php

namespace Database\Factories;

use App\Enums\ShaCoverageStatus;
use App\Enums\ShaValueType;
use App\Models\CanonicalShaFact;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShaAccountRow>
 */
class ShaAccountRowFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sha_account_id' => ShaAccount::factory(), 'canonical_sha_fact_id' => CanonicalShaFact::factory(), 'hc' => 'HC.1', 'hp' => 'HP.1', 'hf' => 'HF.1', 'fs' => 'FS.1', 'expenditure_type' => 'CURRENT', 'value' => 1000000, 'unit' => 'ETB', 'disease_code' => null, 'disease_classification_version' => null, 'value_type' => ShaValueType::Reported, 'coverage_status' => ShaCoverageStatus::Complete, 'lineage' => [],
        ];
    }
}
