<?php

namespace Database\Factories;

use App\Enums\SourceDecisionCandidateClassification;
use App\Enums\SourceDecisionDiscrepancyType;
use App\Models\SourceDecision;
use App\Models\SourceDecisionCandidate;
use App\Models\StagedSource;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SourceDecisionCandidate>
 */
class SourceDecisionCandidateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'source_decision_id' => SourceDecision::factory(),
            'staged_source_id' => StagedSource::factory(),
            'classification' => SourceDecisionCandidateClassification::Candidate,
            'value_snapshot' => ['value' => null, 'unit' => 'ETB'],
            'assessment' => [
                'authority' => 'not_assessed', 'authorization' => 'not_assessed', 'fit' => 'not_assessed',
                'method' => 'not_assessed', 'completeness' => 'not_assessed', 'type' => 'not_assessed',
                'uncertainty' => 'not_assessed', 'timeliness' => 'not_assessed', 'reproducibility' => 'not_assessed',
            ],
            'discrepancy_type' => SourceDecisionDiscrepancyType::None,
            'assessment_notes' => null,
        ];
    }
}
