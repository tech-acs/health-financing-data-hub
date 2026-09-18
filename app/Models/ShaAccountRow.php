<?php

namespace App\Models;

use App\Enums\ShaCoverageStatus;
use App\Enums\ShaValueType;
use Database\Factories\ShaAccountRowFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShaAccountRow extends Model
{
    /** @use HasFactory<ShaAccountRowFactory> */
    use HasFactory;

    protected $fillable = ['sha_account_id', 'canonical_sha_fact_id', 'source_decision_id', 'sha_balancing_adjustment_id', 'expenditure_type', 'value', 'unit', 'value_type', 'coverage_status', 'lineage'];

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

    /** @return HasMany<ShaAccountRowDimension, $this> */
    /** @return HasMany<ShaAccountRowDimension, $this> */
    public function dimensions(): HasMany
    {
        return $this->hasMany(ShaAccountRowDimension::class);
    }

    public function coordinate(string $dimension): ?string
    {
        $coordinate = $this->relationLoaded('dimensions')
            ? $this->dimensions->first(fn (ShaAccountRowDimension $coordinate): bool => $coordinate->classification->dimension === strtoupper($dimension))
            : $this->dimensions()->whereHas('classification', fn ($query) => $query->where('dimension', strtoupper($dimension)))->with('code')->first();

        return $coordinate?->code?->code;
    }

    public function coordinateVersion(string $dimension): ?string
    {
        $coordinate = $this->relationLoaded('dimensions')
            ? $this->dimensions->first(fn (ShaAccountRowDimension $coordinate): bool => $coordinate->classification->dimension === strtoupper($dimension))
            : $this->dimensions()->whereHas('classification', fn ($query) => $query->where('dimension', strtoupper($dimension)))->with('classification')->first();

        return $coordinate?->classification?->version;
    }
}
