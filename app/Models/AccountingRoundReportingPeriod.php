<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

class AccountingRoundReportingPeriod extends Pivot
{
    protected $table = 'accounting_round_reporting_period';

    protected static function booted(): void
    {
        $assertDraft = function (AccountingRoundReportingPeriod $period): void {
            $round = AccountingRound::query()->find($period->accounting_round_id);
            if ($round !== null && $round->getRawOriginal('status') !== 'DRAFT') {
                throw new \LogicException('Accounting round reporting periods are immutable after activation.');
            }
        };

        static::creating($assertDraft);
        static::updating($assertDraft);
        static::deleting($assertDraft);
    }
}
