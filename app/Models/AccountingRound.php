<?php

namespace App\Models;

use App\Enums\CurrencyBasis;
use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingRound extends Model
{
    use HasInstanceScope;

    protected $fillable = [
        'round_id', 'country_code', 'name', 'description', 'purpose', 'analytical_scope',
        'methodology_version', 'reporting_currency', 'currency_basis', 'exchange_rate_basis',
        'classification_versions', 'assumptions', 'limitations', 'preparation_notes',
        'status', 'created_by_user_id', 'opened_at', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'currency_basis' => CurrencyBasis::class,
            'classification_versions' => 'array',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return BelongsToMany<ReportingPeriod, $this> */
    public function periods(): BelongsToMany
    {
        return $this->belongsToMany(ReportingPeriod::class, 'accounting_round_reporting_period');
    }

    public function inputs(): HasMany
    {
        return $this->hasMany(AccountingRoundInput::class);
    }

    public function sourceDecisions(): HasMany
    {
        return $this->hasMany(SourceDecision::class);
    }

    public function shaAccounts(): HasMany
    {
        return $this->hasMany(ShaAccount::class);
    }

    public function releasePackages(): HasMany
    {
        return $this->hasMany(StatisticalReleasePackage::class);
    }

    public function metadataIsEditable(): bool
    {
        $hasShaAccounts = $this->relationLoaded('shaAccounts')
            ? $this->shaAccounts->isNotEmpty()
            : ($this->getAttribute('sha_accounts_count') ?? $this->shaAccounts()->exists());

        return $this->getRawOriginal('status') === 'OPEN' && ! $hasShaAccounts;
    }
}
