<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingRoundInput extends Model
{
    protected $fillable = ['accounting_round_id', 'canonical_sha_fact_id', 'source_decision_id', 'selected_by_user_id'];

    public function round(): BelongsTo
    {
        return $this->belongsTo(AccountingRound::class, 'accounting_round_id');
    }

    public function fact(): BelongsTo
    {
        return $this->belongsTo(CanonicalShaFact::class, 'canonical_sha_fact_id');
    }

    public function sourceDecision(): BelongsTo
    {
        return $this->belongsTo(SourceDecision::class);
    }
}
