<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

class AccountingRoundClassification extends Pivot
{
    protected $table = 'accounting_round_classification';

    protected static function booted(): void
    {
        $assertDraft = function (AccountingRoundClassification $classification): void {
            $round = AccountingRound::query()->find($classification->accounting_round_id);
            if ($round !== null && $round->getRawOriginal('status') !== 'DRAFT') {
                throw new \LogicException('Accounting round classifications are immutable after activation.');
            }
        };

        static::creating($assertDraft);
        static::updating($assertDraft);
        static::deleting($assertDraft);
    }
}
