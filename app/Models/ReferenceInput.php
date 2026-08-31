<?php

namespace App\Models;

use App\Enums\ReferenceInputDataType;
use App\Enums\ReferenceInputStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\ReferenceInputFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReferenceInput extends Model
{
    /** @use HasFactory<ReferenceInputFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['reference_id', 'country_code', 'series_key', 'label', 'source_name', 'source_path', 'vintage', 'period', 'value', 'unit', 'currency_basis', 'data_type', 'checksum', 'lineage', 'approval_context', 'status', 'version', 'created_by_user_id', 'reviewer_user_id', 'approver_user_id', 'approval_work_id', 'approved_at', 'retired_at'];

    protected static function booted(): void
    {
        static::updating(function (ReferenceInput $input): void {
            $retiring = $input->getRawOriginal('status') === ReferenceInputStatus::Approved->value
                && $input->getRawOriginal('status') !== $input->getAttribute('status')
                && $input->getAttribute('status') === ReferenceInputStatus::Retired
                && array_diff(array_keys($input->getDirty()), ['status', 'retired_at']) === [];
            if (in_array($input->getRawOriginal('status'), [ReferenceInputStatus::Approved->value, ReferenceInputStatus::Retired->value], true) && ! $retiring) {
                throw new \LogicException('Approved reference inputs are immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('Reference inputs cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['status' => ReferenceInputStatus::class, 'data_type' => ReferenceInputDataType::class, 'value' => 'decimal:8', 'lineage' => 'array', 'approval_context' => 'array', 'approved_at' => 'datetime', 'retired_at' => 'datetime'];
    }

    public function dependencies(): HasMany
    {
        return $this->hasMany(IndicatorContractDependency::class);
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
}
