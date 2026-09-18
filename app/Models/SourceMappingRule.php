<?php

namespace App\Models;

use App\Enums\ExpenditureType;
use App\Enums\SourceMappingRuleStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\SourceMappingRuleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SourceMappingRule extends Model
{
    /** @use HasFactory<SourceMappingRuleFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = [
        'rule_id', 'data_source_id', 'country_code', 'source_system', 'source_code', 'source_label', 'source_classification', 'source_classification_version', 'icha_dimensions', 'icha_classification_versions', 'expenditure_type', 'split_ratio', 'split_basis',
        'status', 'version', 'created_by_user_id', 'approved_by_user_id', 'effective_from', 'effective_until', 'retired_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => SourceMappingRuleStatus::class,
            'icha_dimensions' => 'array',
            'icha_classification_versions' => 'array',
            'expenditure_type' => ExpenditureType::class,
            'split_ratio' => 'decimal:8',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
            'retired_at' => 'datetime',
        ];
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    public function rows(): HasMany
    {
        return $this->hasMany(SourceRow::class, 'mapping_rule_id');
    }

    public function canonicalFacts(): HasMany
    {
        return $this->hasMany(CanonicalShaFact::class, 'mapping_rule_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }
}
