<?php

namespace Database\Factories;

use App\Models\TabularPreparationRevision;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TabularPreparationRevision> */
class TabularPreparationRevisionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        $configuration = [
            'name' => fake()->words(2, true), 'target_series' => fake()->slug(),
            'description' => fake()->sentence(), 'expected_headers' => ['id'],
            'coverage' => null, 'requires_review' => false,
            'fields' => [['position' => 1, 'name' => 'identifier', 'meaning' => 'Identifier', 'required' => true]],
            'parser' => ['format' => 'CSV', 'encoding' => 'UTF-8', 'delimiter' => ',', 'header_record' => 1],
            'source_metadata' => [], 'source_coverage' => '2026',
        ];

        return [
            'country_code' => config('health_financing.instance.country_code'),
            'warehouse_dataset_series_id' => null,
            'reference_version_id' => null,
            'created_by_user_id' => User::factory(),
            'name' => $configuration['name'], 'status' => 'DRAFT',
            'schema_version' => 1, 'configuration' => $configuration,
            'content_hash' => hash('sha256', json_encode($configuration, JSON_THROW_ON_ERROR)),
        ];
    }

    public function forLakeVersion(WarehouseDatasetVersion $version): static
    {
        return $this->state(function (array $attributes) use ($version): array {
            $configuration = $attributes['configuration'];
            $configuration['source_metadata'] = $version->getAttribute('pipeline_manifest')['field_descriptions'] ?? [];
            $configuration['source_coverage'] = $version->edition->coverage;

            return [
                'country_code' => $version->country_code,
                'warehouse_dataset_series_id' => $version->edition->warehouse_dataset_series_id,
                'reference_version_id' => $version->id,
                'configuration' => $configuration,
                'content_hash' => hash('sha256', json_encode($configuration, JSON_THROW_ON_ERROR)),
            ];
        });
    }
}
