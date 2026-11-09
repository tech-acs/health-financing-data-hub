<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;

class ExchangeDatasetRelationship extends Model
{
    use HasInstanceScope;

    protected $fillable = ['country_code', 'left_dataset_id', 'left_field', 'right_dataset_id', 'right_field', 'description', 'created_by_user_id'];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Dataset relationships are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('Dataset relationships are immutable.'));
    }
}
