<?php

namespace Database\Factories;

use App\Enums\DisclosureClearanceDecision;
use App\Models\DisclosureClearance;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DisclosureClearance>
 */
class DisclosureClearanceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'clearance_id' => (string) Str::uuid(),
            'country_code' => config('health_financing.instance.country_code'),
            'artifact_type' => 'derived_indicator',
            'artifact_id' => 1,
            'output_type' => 'derived_indicator',
            'output_id' => 1,
            'audience' => 'private',
            'assessment' => ['re_identification' => 'LOW', 'small_cell' => 'LOW', 'geography' => 'LOW', 'uniqueness' => 'LOW', 'sensitive_group' => 'LOW', 'differencing' => 'LOW', 'package_combination' => 'LOW', 'audience' => 'LOW', 'source_terms' => 'LOW'],
            'source_terms' => ['publication_allowed' => true],
            'decision' => DisclosureClearanceDecision::Pending,
            'transformation' => null,
            'limitations' => null,
            'reviewer_user_id' => User::factory(),
            'manifest_linkage' => ['artifact_version' => 'derived-v1'],
        ];
    }
}
