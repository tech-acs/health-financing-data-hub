<?php

namespace App\Models;

use App\Enums\SourceDecisionCandidateClassification;
use App\Enums\SourceDecisionDiscrepancyType;
use App\Enums\SourceDecisionStatus;
use Database\Factories\SourceDecisionCandidateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $staged_source_id
 * @property array<string, mixed> $assessment
 */
class SourceDecisionCandidate extends Model
{
    /** @use HasFactory<SourceDecisionCandidateFactory> */
    use HasFactory;

    protected $fillable = [
        'source_decision_id', 'staged_source_id', 'classification', 'value_snapshot', 'assessment',
        'discrepancy_type', 'assessment_notes',
    ];

    protected static function booted(): void
    {
        static::updating(function (SourceDecisionCandidate $candidate): void {
            $decision = SourceDecision::query()->find($candidate->source_decision_id);
            if ($decision !== null && in_array($decision->getRawOriginal('status'), [SourceDecisionStatus::Approved->value, SourceDecisionStatus::Blocked->value], true)) {
                throw new \LogicException('Candidates of final source decisions are immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('Decision candidates cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'classification' => SourceDecisionCandidateClassification::class,
            'discrepancy_type' => SourceDecisionDiscrepancyType::class,
            'value_snapshot' => 'array',
            'assessment' => 'array',
        ];
    }

    public function decision(): BelongsTo
    {
        return $this->belongsTo(SourceDecision::class, 'source_decision_id');
    }

    /** @return BelongsTo<StagedSource, $this> */
    public function stagedSource(): BelongsTo
    {
        return $this->belongsTo(StagedSource::class);
    }
}
