<?php

namespace Database\Factories;

use App\Enums\SourceDecisionDiscrepancyType;
use App\Enums\SourceDecisionStatus;
use App\Models\SourceDecision;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SourceDecision>
 */
class SourceDecisionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'decision_id' => (string) Str::uuid(),
            'country_code' => config('health_financing.instance.country_code'),
            'concept' => 'total_health_expenditure',
            'period' => '2024',
            'geography' => 'national',
            'grain' => 'national_total',
            'status' => SourceDecisionStatus::Draft,
            'created_by_user_id' => User::factory(),
            'reviewer_user_id' => null,
            'approver_user_id' => null,
            'approval_work_id' => null,
            'selected_staged_source_id' => null,
            'version' => 'source-decision-v1',
            'discrepancy_type' => SourceDecisionDiscrepancyType::None,
            'decision_notes' => null,
            'limitations' => null,
            'dissent' => null,
            'blocked_reason' => null,
            'release_context' => '2026.2',
            'decided_at' => null,
        ];
    }
}
