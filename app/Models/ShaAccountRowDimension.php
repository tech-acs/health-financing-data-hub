<?php

namespace App\Models;

use Database\Factories\ShaAccountRowDimensionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShaAccountRowDimension extends Model
{
    /** @use HasFactory<ShaAccountRowDimensionFactory> */
    use HasFactory;

    protected $fillable = ['sha_account_row_id', 'icha_classification_id', 'icha_code_id'];

    protected static function booted(): void
    {
        static::creating(function (ShaAccountRowDimension $dimension): void {
            if (! IchaCode::query()->whereKey($dimension->icha_code_id)->where('icha_classification_id', $dimension->icha_classification_id)->exists()) {
                throw new \LogicException('The SHA account row code must belong to its classification.');
            }
        });
        static::updating(fn (): never => throw new \LogicException('SHA account row dimensions are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('SHA account row dimensions are immutable.'));
    }

    /** @return BelongsTo<ShaAccountRow, $this> */
    public function row(): BelongsTo
    {
        return $this->belongsTo(ShaAccountRow::class, 'sha_account_row_id');
    }

    /** @return BelongsTo<IchaClassification, $this> */
    public function classification(): BelongsTo
    {
        return $this->belongsTo(IchaClassification::class, 'icha_classification_id');
    }

    /** @return BelongsTo<IchaCode, $this> */
    public function code(): BelongsTo
    {
        return $this->belongsTo(IchaCode::class, 'icha_code_id');
    }
}
