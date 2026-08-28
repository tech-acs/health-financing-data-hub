<?php

namespace Database\Factories;

use App\Models\SourceAuthorizationGrant;
use App\Models\SourceOwner;
use App\Models\SourceSubmission;
use App\Models\StagedSource;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<StagedSource>
 */
class StagedSourceFactory extends Factory
{
    public function configure(): static
    {
        return $this->afterMaking(function (StagedSource $stagedSource): void {
            $grant = $stagedSource->authorizationGrant;
            $stagedSource->data_source_id ??= $grant?->data_source_id;
            $stagedSource->source_owner_id ??= $grant?->source_owner_id;
        });
    }

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'staged_source_id' => (string) Str::uuid(),
            'source_submission_id' => SourceSubmission::factory(),
            'source_authorization_grant_id' => SourceAuthorizationGrant::factory()->state([
                'status' => 'ACTIVE',
                'effective_from' => now()->subDay(),
                'effective_until' => now()->addYear(),
            ]),
            'source_owner_id' => SourceOwner::factory(),
            'country_code' => config('health_financing.instance.country_code'),
            'checksum' => hash('sha256', 'staged-source'),
            'byte_size' => null,
            'storage_disk' => null,
            'file_path' => null,
            'payload_content' => '{"metadata":{}}',
            'original_filename' => null,
            'detected_mime' => null,
            'channel' => 'manual_fallback',
            'schema_version' => config('health_financing.ingestion.schema_version'),
            'adapter_name' => 'manual-envelope',
            'adapter_version' => '1.0.0',
            'parser_version' => config('health_financing.ingestion.parser_version'),
            'validation_version' => config('health_financing.ingestion.validation_version'),
            'code_list_version' => config('health_financing.ingestion.code_list_version'),
            'cross_walk_version' => config('health_financing.ingestion.cross_walk_version'),
            'transformation_version' => null,
            'staged_at' => now(),
            'data_usage_terms' => 'Retain for seven years. Internal Ethiopia analytical reuse. Owner clearance required for publication.',
            'retention_until' => now()->addYears(7),
            'authorization_snapshot' => ['grant_id' => 1],
            'payload_manifest' => ['metadata' => ['source_system' => 'IFMIS', 'concepts' => ['total_health_expenditure'], 'period' => '2024', 'geography' => 'national']],
            'correction_of_submission_id' => null,
        ];
    }
}
