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

    protected $attributes = ['is_current' => false];

    protected $fillable = ['country_code', 'processing_run_id', 'built_in_pipeline_run_id', 'exchange_dataset_edition_id', 'output_name', 'metadata', 'records', 'version_number', 'is_current'];

    protected function casts(): array
    {
        return ['metadata' => 'array', 'records' => 'array', 'is_current' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $dataset): void {
            if (array_diff(array_keys($dataset->getDirty()), ['is_current']) !== []) {
                throw new \LogicException('Admitted dataset content and version are immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('Admitted datasets cannot be deleted.'));
    }
}
