<?php

namespace Database\Factories;

use App\Enums\ShaCoverageStatus;
use App\Enums\ShaValueType;
use App\Models\CanonicalShaFact;
use App\Models\IchaClassification;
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
            'sha_account_id' => ShaAccount::factory(), 'canonical_sha_fact_id' => CanonicalShaFact::factory(), 'expenditure_type' => 'CURRENT', 'value' => 1000000, 'unit' => 'ETB', 'value_type' => ShaValueType::Reported, 'coverage_status' => ShaCoverageStatus::Complete, 'lineage' => [],
        ];
    }

    /** @param array<string, string> $coordinates */
    public function withCoordinates(array $coordinates): static
    {
        return $this->afterCreating(function (ShaAccountRow $row) use ($coordinates): void {
            foreach ($coordinates as $dimension => $code) {
                $classification = IchaClassification::query()
                    ->where('dimension', strtoupper($dimension))
                    ->whereHas('codes', fn ($query) => $query->where('code', $code))
                    ->firstOrFail();
                $row->dimensions()->create([
                    'icha_classification_id' => $classification->id,
                    'icha_code_id' => $classification->codes()->where('code', $code)->firstOrFail()->id,
                ]);
            }
        });
    }
}
