<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;

/**
 * @property array<string, mixed> $metadata
 * @property array<int, array<string, mixed>> $records
 */
class ExchangeDataset extends Model
{
    use HasInstanceScope;

    protected $fillable = ['country_code', 'processing_run_id', 'output_name', 'metadata', 'records'];

    protected function casts(): array
    {
        return ['metadata' => 'array', 'records' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Admitted datasets are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('Admitted datasets cannot be deleted.'));
    }
}
