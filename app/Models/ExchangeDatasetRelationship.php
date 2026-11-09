<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read ExchangeDataset $leftDataset
 * @property-read ExchangeDataset $rightDataset
 */
class ExchangeDatasetRelationship extends Model
{
    use HasInstanceScope;

    protected $fillable = ['country_code', 'left_dataset_id', 'left_field', 'right_dataset_id', 'right_field', 'description', 'created_by_user_id'];

    public function leftDataset(): BelongsTo
    {
        return $this->belongsTo(ExchangeDataset::class, 'left_dataset_id');
    }

    public function rightDataset(): BelongsTo
    {
        return $this->belongsTo(ExchangeDataset::class, 'right_dataset_id');
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Dataset relationships are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('Dataset relationships are immutable.'));
    }
}
