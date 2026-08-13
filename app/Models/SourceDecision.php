<?php

namespace App\Models;

use App\Enums\SourceDecisionDiscrepancyType;
use App\Enums\SourceDecisionStatus;
use Database\Factories\SourceDecisionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SourceDecision extends Model
{
    /** @use HasFactory<SourceDecisionFactory> */
    use HasFactory;

    protected $fillable = [
        'decision_id', 'country_code', 'concept', 'period', 'geography', 'grain', 'status',
        'created_by_user_id', 'reviewer_user_id', 'approver_user_id', 'approval_work_id',
        'selected_staged_source_id', 'version', 'discrepancy_type', 'decision_notes', 'limitations',
        'dissent', 'blocked_reason', 'release_context', 'decided_at',
    ];

    protected static function booted(): void
    {
        static::updating(function (SourceDecision $decision): void {
            if (in_array($decision->getRawOriginal('status'), [SourceDecisionStatus::Approved->value, SourceDecisionStatus::Blocked->value], true)) {
                throw new \LogicException('Final source decisions are immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('Source decisions cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'status' => SourceDecisionStatus::class,
            'discrepancy_type' => SourceDecisionDiscrepancyType::class,
            'decided_at' => 'datetime',
        ];
    }

    public function candidates(): HasMany
    {
        return $this->hasMany(SourceDecisionCandidate::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_user_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_user_id');
    }

    public function approvalWork(): BelongsTo
    {
        return $this->belongsTo(ApprovalWork::class);
    }

    public function selectedStagedSource(): BelongsTo
    {
        return $this->belongsTo(StagedSource::class, 'selected_staged_source_id');
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', SourceDecisionStatus::Approved->value);
    }

    public function scopeBlockedScope(Builder $query, string $concept, string $period, string $geography, string $grain): Builder
    {
        return $query->where('concept', $concept)
            ->where('period', $period)
            ->where('geography', $geography)
            ->where('grain', $grain)
            ->where('status', SourceDecisionStatus::Blocked->value);
    }
}
