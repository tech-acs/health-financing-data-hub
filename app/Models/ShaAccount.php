<?php

namespace App\Models;

use App\Enums\ShaAccountStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\ShaAccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @property array<string, mixed>|null $revenue_evidence */
class ShaAccount extends Model
{
    /** @use HasFactory<ShaAccountFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['account_id', 'country_code', 'accounting_round_id', 'period', 'geography', 'version', 'status', 'method_version', 'created_by_user_id', 'reviewer_user_id', 'approver_user_id', 'approval_work_id', 'is_partial', 'partial_scope', 'limitations', 'rejection_reason', 'decided_at', 'source_lineage', 'mapping_lineage', 'revenue_evidence'];

    protected function casts(): array
    {
        return ['status' => ShaAccountStatus::class, 'source_lineage' => 'array', 'mapping_lineage' => 'array', 'revenue_evidence' => 'array', 'is_partial' => 'boolean', 'partial_scope' => 'array', 'limitations' => 'array', 'decided_at' => 'datetime'];
    }

    /** @return HasMany<ShaAccountRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(ShaAccountRow::class);
    }

    public function reconciliationChecks(): HasMany
    {
        return $this->hasMany(ShaReconciliationCheck::class);
    }

    public function balancingAdjustments(): HasMany
    {
        return $this->hasMany(ShaBalancingAdjustment::class);
    }

    public function qualityFindings(): HasMany
    {
        return $this->hasMany(ShaAccountQualityFinding::class);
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

    public function accountingRound(): BelongsTo
    {
        return $this->belongsTo(AccountingRound::class);
    }
}
