<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;

/** @property-read Pivot $pivot */
class IchaClassification extends Model
{
    use HasFactory;

    protected $fillable = [
        'dimension', 'version', 'title', 'source_name', 'source_uri', 'source_published_year',
        'verification_status', 'verified_at', 'notes', 'framework_role', 'classification_group', 'sort_order',
    ];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime'];
    }

    /** @return HasMany<IchaCode, $this> */
    public function codes(): HasMany
    {
        return $this->hasMany(IchaCode::class)->orderBy('code');
    }

    /** @return BelongsToMany<AccountingRound, $this, AccountingRoundClassification, 'pivot'> */
    public function accountingRounds(): BelongsToMany
    {
        return $this->belongsToMany(AccountingRound::class, 'accounting_round_classification')
            ->using(AccountingRoundClassification::class)
            ->withPivot('maximum_level')
            ->withTimestamps();
    }

    public function isCore(): bool
    {
        return $this->framework_role === 'CORE';
    }

    public function isVerified(): bool
    {
        return $this->verification_status === 'VERIFIED';
    }
}
