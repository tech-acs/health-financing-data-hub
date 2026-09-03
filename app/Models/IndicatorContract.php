<?php

namespace App\Models;

use App\Enums\IndicatorContractStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\IndicatorContractFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IndicatorContract extends Model
{
    /** @use HasFactory<IndicatorContractFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['contract_id', 'country_code', 'code', 'version', 'title', 'domain', 'definition', 'numerator', 'denominator', 'unit', 'period', 'disease_applicability', 'disease_classification_version', 'disease_aggregation', 'disease_scope', 'geography_applicability', 'geography_levels', 'geography_aggregation', 'source_path', 'calculation_method', 'quality_rules', 'limitations', 'status', 'created_by_user_id', 'reviewer_user_id', 'approver_user_id', 'approval_work_id', 'decided_at', 'retired_at', 'supersedes_id'];

    protected static function booted(): void
    {
        static::updating(function (IndicatorContract $contract): void {
            $retiring = $contract->getRawOriginal('status') === IndicatorContractStatus::Approved->value
                && $contract->getRawOriginal('status') !== $contract->getAttribute('status')
                && $contract->getAttribute('status') === IndicatorContractStatus::Retired
                && array_diff(array_keys($contract->getDirty()), ['status', 'retired_at']) === [];
            if (in_array($contract->getRawOriginal('status'), [IndicatorContractStatus::Approved->value, IndicatorContractStatus::Retired->value], true) && ! $retiring) {
                throw new \LogicException('Approved indicator contracts are immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('Indicator contracts cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['status' => IndicatorContractStatus::class, 'quality_rules' => 'array', 'limitations' => 'array', 'disease_scope' => 'array', 'geography_levels' => 'array', 'decided_at' => 'datetime', 'retired_at' => 'datetime'];
    }

    public function dependencies(): HasMany
    {
        return $this->hasMany(IndicatorContractDependency::class);
    }

    public function derivedIndicators(): HasMany
    {
        return $this->hasMany(DerivedIndicator::class, 'indicator_contract_id');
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

    /** @return BelongsTo<ApprovalWork, $this> */
    public function approvalWork(): BelongsTo
    {
        return $this->belongsTo(ApprovalWork::class);
    }

    public function supersededContract(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }
}
