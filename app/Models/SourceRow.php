<?php

namespace App\Models;

use App\Enums\SourceRowStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\SourceRowFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SourceRow extends Model
{
    /** @use HasFactory<SourceRowFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = [
        'source_row_id', 'staged_source_id', 'mapping_rule_id', 'country_code', 'concept', 'source_code', 'source_label',
        'value', 'unit', 'period', 'geography', 'status', 'unmatched_reason', 'payload_locator', 'raw_payload', 'lineage', 'created_by_user_id',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('retention', function (Builder $query): void {
            $query->whereNotExists(function ($withdrawals): void {
                $withdrawals->selectRaw('1')->from('source_authorization_withdrawals as withdrawn')
                    ->join('staged_sources as source', 'source.id', '=', 'source_rows.staged_source_id')
                    ->whereColumn('withdrawn.source_authorization_grant_id', 'source.source_authorization_grant_id')
                    ->whereColumn('withdrawn.country_code', 'source_rows.country_code')
                    ->whereColumn('withdrawn.concept', 'source_rows.concept')
                    ->whereColumn('withdrawn.period', 'source_rows.period')
                    ->whereColumn('withdrawn.geography', 'source_rows.geography')
                    ->whereJsonContains('withdrawn.operations', 'retention');
            });
        });
        static::updating(function (SourceRow $row): void {
            $immutableFields = ['staged_source_id', 'concept', 'source_code', 'source_label', 'value', 'unit', 'period', 'geography', 'payload_locator', 'raw_payload', 'lineage'];
            if (array_intersect($immutableFields, array_keys($row->getDirty())) !== []) {
                throw new \LogicException('Source rows are immutable after intake.');
            }
        });
    }

    protected function casts(): array
    {
        return ['status' => SourceRowStatus::class, 'value' => 'decimal:8', 'raw_payload' => 'array', 'lineage' => 'array'];
    }

    public function stagedSource(): BelongsTo
    {
        return $this->belongsTo(StagedSource::class);
    }

    public function mappingRule(): BelongsTo
    {
        return $this->belongsTo(SourceMappingRule::class, 'mapping_rule_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function canonicalFacts(): HasMany
    {
        return $this->hasMany(CanonicalShaFact::class, 'source_row_id');
    }

    public function exclusions(): HasMany
    {
        return $this->hasMany(SourceRowExclusion::class);
    }
}
