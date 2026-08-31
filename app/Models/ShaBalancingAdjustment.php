<?php

namespace App\Models;

use App\Enums\ShaAdjustmentStatus;
use Database\Factories\ShaBalancingAdjustmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShaBalancingAdjustment extends Model
{
    /** @use HasFactory<ShaBalancingAdjustmentFactory> */
    use HasFactory;

    protected $fillable = ['sha_account_id', 'value', 'method', 'assumptions', 'reliability', 'status', 'reviewer_user_id', 'approver_user_id', 'approval_work_id', 'lineage', 'approved_at'];

    protected function casts(): array
    {
        return ['status' => ShaAdjustmentStatus::class, 'value' => 'decimal:8', 'lineage' => 'array', 'approved_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ShaAccount::class, 'sha_account_id');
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
}
