<?php

namespace Database\Factories;

use App\Enums\SourceReplayStatus;
use App\Models\SourceReplay;
use App\Models\StagedSource;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SourceReplay>
 */
class SourceReplayFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'replay_id' => (string) Str::uuid(),
            'staged_source_id' => StagedSource::factory(),
            'requested_by_user_id' => User::factory(),
            'status' => SourceReplayStatus::Pending,
            'version_bundle' => ['schema_version' => 'source-envelope-v1'],
            'authorization_snapshot' => ['grant_id' => 1],
            'input_checksum' => hash('sha256', 'replay-input'),
            'output_checksum' => null,
            'blocked_reason' => null,
            'failure_details' => null,
            'started_at' => null,
            'completed_at' => null,
        ];
    }
}
