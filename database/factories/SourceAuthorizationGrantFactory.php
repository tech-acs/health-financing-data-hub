<?php

namespace Database\Factories;

use App\Models\SourceAuthorizationGrant;
use App\Models\SourceOwner;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SourceAuthorizationGrant>
 */
class SourceAuthorizationGrantFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'source_owner_id' => SourceOwner::factory(),
            'country_code' => config('health_financing.instance.country_code'),
            'source_name' => 'Ethiopia health financing source',
            'source_family' => 'health-expenditure',
            'concepts' => ['total_health_expenditure'],
            'periods' => ['2024'],
            'geographies' => ['national'],
            'operations' => ['access', 'staging'],
            'retention_terms' => 'Retain for seven years',
            'reuse_terms' => 'Internal Ethiopia analytical reuse',
            'publication_terms' => 'Owner clearance required',
            'effective_from' => now()->subDay(),
            'effective_until' => now()->addYear(),
            'status' => 'DRAFT',
            'superseded_by_id' => null,
            'revoked_by_user_id' => null,
            'revocation_reason' => null,
            'created_by_user_id' => User::factory()->instanceAdministrator(),
            'reviewed_by_user_id' => null,
            'activated_by_user_id' => null,
            'evidence_uri' => 'https://example.test/grant-evidence',
            'evidence_reference' => 'GRANT-EVIDENCE-001',
        ];
    }
}
