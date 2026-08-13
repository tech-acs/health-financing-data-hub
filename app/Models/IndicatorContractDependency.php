<?php

namespace App\Models;

use Database\Factories\IndicatorContractDependencyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IndicatorContractDependency extends Model
{
    /** @use HasFactory<IndicatorContractDependencyFactory> */
    use HasFactory;

    protected $fillable = ['indicator_contract_id', 'sha_account_id', 'reference_input_id', 'dependency_type', 'dependency_role', 'version_snapshot', 'required', 'lineage'];

    protected function casts(): array
    {
        return ['required' => 'boolean', 'lineage' => 'array'];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(IndicatorContract::class, 'indicator_contract_id');
    }

    public function shaAccount(): BelongsTo
    {
        return $this->belongsTo(ShaAccount::class);
    }

    public function referenceInput(): BelongsTo
    {
        return $this->belongsTo(ReferenceInput::class);
    }
}
