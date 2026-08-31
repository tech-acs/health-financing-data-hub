<?php

namespace Database\Factories;

use App\Enums\SourceIngestionPipelineStatus;
use App\Models\DataSource;
use App\Models\SourceIngestionPipeline;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SourceIngestionPipeline>
 */
class SourceIngestionPipelineFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'pipeline_id' => (string) Str::uuid(),
            'data_source_id' => DataSource::factory(),
            'country_code' => config('health_financing.instance.country_code'),
            'name' => 'File ingestion pipeline',
            'description' => 'Parses governed source files before staging.',
            'version' => '1.0.0',
            'status' => SourceIngestionPipelineStatus::Draft,
            'created_by_user_id' => User::factory(),
            'activated_by_user_id' => null,
            'activated_at' => null,
            'retired_at' => null,
            'retirement_reason' => null,
        ];
    }
}
