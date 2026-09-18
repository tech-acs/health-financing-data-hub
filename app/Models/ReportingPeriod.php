<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class ReportingPeriod extends Model
{
    use HasInstanceScope;

    protected $fillable = ['period_id', 'country_code', 'label', 'period_type', 'starts_on', 'ends_on', 'is_active'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'is_active' => 'boolean'];
    }

    /** @return BelongsToMany<AccountingRound, $this, AccountingRoundReportingPeriod, 'pivot'> */
    public function rounds(): BelongsToMany
    {
        return $this->belongsToMany(AccountingRound::class, 'accounting_round_reporting_period')
            ->using(AccountingRoundReportingPeriod::class);
    }
}
