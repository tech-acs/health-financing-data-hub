<?php

namespace App\Models;

use App\Enums\ShaReconciliationStatus;
use Database\Factories\ShaReconciliationCheckFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShaReconciliationCheck extends Model
{
    /** @use HasFactory<ShaReconciliationCheckFactory> */
    use HasFactory;

    protected $fillable = ['sha_account_id', 'check_type', 'expected_value', 'actual_value', 'difference', 'status', 'details'];

    protected function casts(): array
    {
        return ['status' => ShaReconciliationStatus::class, 'expected_value' => 'decimal:8', 'actual_value' => 'decimal:8', 'difference' => 'decimal:8', 'details' => 'array'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ShaAccount::class, 'sha_account_id');
    }
}
