<?php

namespace App\Models;

use App\Enums\StatisticalReleasePackageStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\StatisticalReleasePackageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StatisticalReleasePackage extends Model
{
    /** @use HasFactory<StatisticalReleasePackageFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['package_id', 'country_code', 'accounting_round_id', 'reference_period', 'reference_periods', 'version', 'scope', 'is_partial', 'included_outputs', 'excluded_outputs', 'domain_gaps', 'quality_assessment', 'limitations', 'methods', 'adjustments', 'provenance', 'dependency_manifest', 'status', 'is_current', 'created_by_user_id', 'reviewer_user_id', 'approver_user_id', 'approval_work_id', 'decided_at', 'rejection_reason', 'superseded_by_id', 'withdrawn_at', 'withdrawal_reason', 'withdrawal_scope', 'affected_dependencies'];

    protected static function booted(): void
    {
        static::updating(function (StatisticalReleasePackage $package): void {
            if (in_array($package->getRawOriginal('status'), [StatisticalReleasePackageStatus::Superseded->value, StatisticalReleasePackageStatus::Withdrawn->value], true)) {
                throw new \LogicException('Governed release packages are immutable.');
            }
            $governanceTransition = $package->getRawOriginal('status') === StatisticalReleasePackageStatus::Approved->value
                && in_array($package->getAttribute('status'), [StatisticalReleasePackageStatus::Superseded, StatisticalReleasePackageStatus::Withdrawn], true)
                && array_diff(array_keys($package->getDirty()), ['status', 'is_current', 'superseded_by_id', 'withdrawn_at', 'withdrawal_reason', 'withdrawal_scope', 'affected_dependencies', 'updated_at']) === [];
            if ($package->getRawOriginal('status') === StatisticalReleasePackageStatus::Approved->value && ! $governanceTransition) {
                throw new \LogicException('Approved release packages are immutable.');
            }
        });
        static::deleting(function (StatisticalReleasePackage $package): void {
            if ($package->getRawOriginal('status') === StatisticalReleasePackageStatus::Approved->value) {
                throw new \LogicException('Approved release packages cannot be deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return ['status' => StatisticalReleasePackageStatus::class, 'reference_periods' => 'array', 'scope' => 'array', 'is_partial' => 'boolean', 'included_outputs' => 'array', 'excluded_outputs' => 'array', 'domain_gaps' => 'array', 'quality_assessment' => 'array', 'limitations' => 'array', 'methods' => 'array', 'adjustments' => 'array', 'provenance' => 'array', 'dependency_manifest' => 'array', 'is_current' => 'boolean', 'decided_at' => 'datetime', 'withdrawn_at' => 'datetime', 'withdrawal_scope' => 'array', 'affected_dependencies' => 'array'];
    }

    /** @return HasMany<ReleasePackageItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ReleasePackageItem::class);
    }

    public function features(): HasMany
    {
        return $this->hasMany(PresentationModuleFeature::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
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

    public function accountingRound(): BelongsTo
    {
        return $this->belongsTo(AccountingRound::class);
    }
}
