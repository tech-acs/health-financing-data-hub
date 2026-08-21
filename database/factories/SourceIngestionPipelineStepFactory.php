<?php

namespace Database\Factories;

use App\Models\SourceIngestionPipeline;
use App\Models\SourceIngestionPipelineStep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SourceIngestionPipelineStep>
 */
class SourceIngestionPipelineStepFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'source_ingestion_pipeline_id' => SourceIngestionPipeline::factory(),
            'position' => 1,
            'adapter_key' => 'file_parser',
            'adapter_version' => '1.0.0',
            'configuration' => [],
        ];
    }
}
