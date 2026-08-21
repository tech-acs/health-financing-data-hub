<?php

namespace Database\Factories;

use App\Models\DataSource;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceIngestionPipeline;
use App\Models\SourceIngestionPipelineStep;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SourceAuthorizationGrant>
 */
class SourceAuthorizationGrantFactory extends Factory
{
    public function configure(): static
    {
        return $this->afterMaking(function (SourceAuthorizationGrant $grant): void {
            if ($grant->source_owner_id === null) {
                $grant->source_owner_id = $grant->dataSource?->source_owner_id;
            }
        })->afterCreating(function (SourceAuthorizationGrant $grant): void {
            if ($grant->getRawOriginal('status') !== 'ACTIVE' || $grant->ingestionPipelines()->exists()) {
                return;
            }

            $pipeline = SourceIngestionPipeline::factory()->create([
                'source_authorization_grant_id' => $grant->id,
                'country_code' => $grant->country_code,
                'status' => 'ACTIVE',
            ]);
            SourceIngestionPipelineStep::create([
                'source_ingestion_pipeline_id' => $pipeline->id,
                'position' => 1,
                'adapter_key' => 'file_parser',
                'adapter_version' => '1.0.0',
                'configuration' => [],
            ]);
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
            'data_source_id' => DataSource::factory(),
            'country_code' => config('health_financing.instance.country_code'),
            'source_name' => 'Ethiopia health financing source',
            'concepts' => ['total_health_expenditure'],
            'periods' => ['2024'],
            'geographies' => ['national'],
            'grains' => ['national_total'],
            'operations' => ['access', 'staging', 'transformation'],
            'retention_terms' => 'Retain for seven years',
            'reuse_terms' => 'Internal Ethiopia analytical reuse',
            'publication_terms' => 'Owner clearance required',
            'effective_from' => now()->subDay(),
            'effective_until' => now()->addYear(),
            'status' => 'DRAFT',
            'superseded_by_id' => null,
            'revoked_by_user_id' => null,
            'revocation_reason' => null,
            'revocation_contact' => 'source-owner@example.test',
            'created_by_user_id' => User::factory()->instanceAdministrator(),
            'reviewed_by_user_id' => null,
            'activated_by_user_id' => null,
            'evidence_uri' => 'https://example.test/grant-evidence',
            'evidence_reference' => 'GRANT-EVIDENCE-001',
        ];
    }
}
