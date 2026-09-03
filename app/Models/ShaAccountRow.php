<?php

namespace App\Models;

use App\Enums\ShaCoverageStatus;
use App\Enums\ShaValueType;
use Database\Factories\ShaAccountRowFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShaAccountRow extends Model
{
    /** @use HasFactory<ShaAccountRowFactory> */
    use HasFactory;

    protected $fillable = ['sha_account_id', 'canonical_sha_fact_id', 'source_decision_id', 'sha_balancing_adjustment_id', 'hc', 'hp', 'hf', 'fs', 'expenditure_type', 'value', 'unit', 'disease_code', 'disease_classification_version', 'value_type', 'coverage_status', 'lineage'];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('SHA account rows are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('SHA account rows are immutable.'));
    }

    protected function casts(): array
    {
        return ['value_type' => ShaValueType::class, 'coverage_status' => ShaCoverageStatus::class, 'value' => 'decimal:8', 'lineage' => 'array'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ShaAccount::class, 'sha_account_id');
    }

    public function canonicalFact(): BelongsTo
    {
        return $this->belongsTo(CanonicalShaFact::class);
    }

    public function sourceDecision(): BelongsTo
    {
        return $this->belongsTo(SourceDecision::class);
    }
}
