<?php

namespace App\Models;

use App\Enums\CanonicalShaFactType;
use Database\Factories\CanonicalShaFactFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanonicalShaFact extends Model
{
    /** @use HasFactory<CanonicalShaFactFactory> */
    use HasFactory;

    protected $fillable = [
        'fact_id', 'source_row_id', 'staged_source_id', 'mapping_rule_id', 'country_code', 'period', 'geography',
        'grain', 'fact_type', 'value', 'unit', 'icha_dimensions', 'split_ratio', 'split_basis', 'lineage',
    ];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Canonical SHA facts are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('Canonical SHA facts are immutable.'));
    }

    protected function casts(): array
    {
        return ['fact_type' => CanonicalShaFactType::class, 'value' => 'decimal:8', 'split_ratio' => 'decimal:8', 'icha_dimensions' => 'array', 'lineage' => 'array'];
    }

    public function sourceRow(): BelongsTo
    {
        return $this->belongsTo(SourceRow::class);
    }

    public function stagedSource(): BelongsTo
    {
        return $this->belongsTo(StagedSource::class);
    }

    public function mappingRule(): BelongsTo
    {
        return $this->belongsTo(SourceMappingRule::class, 'mapping_rule_id');
    }
}
