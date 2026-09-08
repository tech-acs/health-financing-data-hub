<?php

namespace App\Models;

use App\Enums\DerivedIndicatorQualityStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\DerivedIndicatorFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DerivedIndicator extends Model
{
    /** @use HasFactory<DerivedIndicatorFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['derived_indicator_id', 'country_code', 'accounting_round_id', 'indicator_contract_id', 'contract_version', 'code', 'result_version', 'period', 'geography', 'geography_id', 'disease_code', 'disease_classification_version', 'value', 'unrounded_value', 'display_value', 'display_precision', 'unit', 'data_type', 'is_restricted', 'restricted_artifact_type', 'restricted_artifact_id', 'numerator_value', 'numerator_unit', 'denominator_value', 'denominator_unit', 'quality_status', 'limitations', 'lineage', 'dependency_manifest', 'calculation_method', 'calculated_by_user_id'];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Derived indicators are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('Derived indicators are immutable.'));
    }

    protected function casts(): array
    {
        return ['quality_status' => DerivedIndicatorQualityStatus::class, 'value' => 'decimal:12', 'display_value' => 'decimal:6', 'numerator_value' => 'decimal:12', 'denominator_value' => 'decimal:12', 'is_restricted' => 'boolean', 'limitations' => 'array', 'lineage' => 'array', 'dependency_manifest' => 'array', 'display_precision' => 'integer'];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(IndicatorContract::class, 'indicator_contract_id');
    }

    public function calculator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'calculated_by_user_id');
    }

    public function accountingRound(): BelongsTo
    {
        return $this->belongsTo(AccountingRound::class);
    }

    public function geographyRecord(): BelongsTo
    {
        return $this->belongsTo(Geography::class, 'geography_id');
    }
}
