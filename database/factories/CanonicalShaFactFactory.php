<?php

namespace Database\Factories;

use App\Enums\CanonicalShaFactType;
use App\Enums\ExpenditureType;
use App\Models\CanonicalShaFact;
use App\Models\IchaClassification;
use App\Models\SourceMappingRule;
use App\Models\SourceRow;
use App\Models\StagedSource;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CanonicalShaFact>
 */
class CanonicalShaFactFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fact_id' => (string) Str::uuid(),
            'source_row_id' => SourceRow::factory(),
            'staged_source_id' => StagedSource::factory(),
            'mapping_rule_id' => SourceMappingRule::factory(),
            'country_code' => config('health_financing.instance.country_code'),
            'expenditure_type' => ExpenditureType::Current,
            'period' => '2024',
            'geography' => 'national',
            'fact_type' => CanonicalShaFactType::Observed,
            'value' => 10000000,
            'unit' => 'ETB',
            'icha_dimensions' => ['HC' => 'HC.5.1'],
            'icha_classification_versions' => fn (array $attributes): array => collect($attributes['icha_dimensions'])
                ->except('expenditure_type')
                ->mapWithKeys(function (mixed $code, string $dimension): array {
                    $dimension = match ($dimension) {
                        'health_care_function' => 'HC',
                        'health_care_provider' => 'HP',
                        'health_financing_scheme' => 'HF',
                        'financing_source' => 'FS',
                        default => strtoupper($dimension),
                    };
                    $version = IchaClassification::query()
                        ->where('dimension', $dimension)
                        ->whereHas('codes', fn ($query) => $query->where('code', $code))
                        ->value('version') ?? 'SHA-2011';

                    return [$dimension => $version];
                })
                ->all(),
            'split_ratio' => 1,
            'split_basis' => null,
            'lineage' => ['source_row_id' => 1],
        ];
    }
}
