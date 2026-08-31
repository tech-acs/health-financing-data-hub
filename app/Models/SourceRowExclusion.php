<?php

namespace App\Models;

use App\Enums\SourceRowExclusionStatus;
use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SourceRowExclusion extends Model
{
    use HasInstanceScope;

    protected $fillable = [
        'source_row_id', 'country_code', 'excluded_ratio', 'reason_code', 'rationale',
        'evidence_reference', 'status', 'created_by_user_id', 'approved_by_user_id',
        'approval_work_id', 'decided_at',
    ];

    protected static function booted(): void
    {
        static::updating(function (SourceRowExclusion $exclusion): void {
            if ($exclusion->getRawOriginal('status') === SourceRowExclusionStatus::Approved->value) {
                throw new \LogicException('Approved boundary exclusions are immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('Boundary exclusions cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'status' => SourceRowExclusionStatus::class,
            'excluded_ratio' => 'decimal:8',
            'decided_at' => 'datetime',
        ];
    }

    public function sourceRow(): BelongsTo
    {
        return $this->belongsTo(SourceRow::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /** @return BelongsTo<ApprovalWork, $this> */
    public function approvalWork(): BelongsTo
    {
        return $this->belongsTo(ApprovalWork::class);
    }
}
