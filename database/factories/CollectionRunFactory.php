<?php

namespace Database\Factories;

use App\Enums\CollectionRunStatus;
use App\Models\CollectionRun;
use App\Models\SourceIngestionPipeline;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CollectionRun>
 */
class CollectionRunFactory extends Factory
{
    public function definition(): array
    {
        return [
            'country_code' => config('health_financing.instance.country_code'),
            'source_ingestion_pipeline_id' => SourceIngestionPipeline::factory(),
            'data_source_id' => fn (array $attributes): int => SourceIngestionPipeline::findOrFail($attributes['source_ingestion_pipeline_id'])->data_source_id,
            'attempted_by_user_id' => User::factory(),
            'channel' => 'lake',
            'status' => CollectionRunStatus::Running,
            'scope' => [],
            'started_at' => now(),
        ];
    }
}
