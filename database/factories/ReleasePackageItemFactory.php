<?php

namespace Database\Factories;

use App\Models\DerivedIndicator;
use App\Models\ReleasePackageItem;
use App\Models\StatisticalReleasePackage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReleasePackageItem>
 */
class ReleasePackageItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'statistical_release_package_id' => StatisticalReleasePackage::factory(),
            'output_type' => 'derived_indicator',
            'sha_account_id' => null,
            'derived_indicator_id' => DerivedIndicator::factory(),
            'output_code' => 'CHE_GDP',
            'output_version' => 'derived-v1',
            'period' => '2024',
            'geography' => 'national',
            'disease_code' => null,
            'disease_classification_version' => null,
            'lineage' => ['pinned' => true],
        ];
    }
}
