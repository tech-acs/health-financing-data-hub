<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property array<int, array<string, mixed>> $output */
class BuiltInPipelineRun extends Model
{
    use HasInstanceScope;

    protected $fillable = ['country_code', 'executed_by_user_id', 'warehouse_dataset_version_id', 'pipeline', 'pipeline_version', 'configuration_version', 'input_checksum', 'status', 'configuration', 'output', 'findings', 'tabular_preparation_revision_id', 'runtime', 'statistics', 'started_at', 'deadline_at', 'completed_at'];

    protected function casts(): array
    {
        return ['configuration' => 'array', 'output' => 'array', 'findings' => 'array', 'runtime' => 'array', 'statistics' => 'array', 'started_at' => 'immutable_datetime', 'deadline_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $run): void {
            if (in_array($run->getRawOriginal('pipeline'), ['tabular', 'standardize', 'pass-through'], true)
                && array_diff(array_keys($run->getDirty()), ['status', 'output', 'findings', 'runtime', 'statistics', 'started_at', 'deadline_at', 'completed_at', 'updated_at']) !== []) {
                throw new \LogicException('Pinned tabular inputs and configuration are immutable.');
            }
            if ($run->getRawOriginal('status') !== 'RUNNING') {
                throw new \LogicException('Completed processing runs are immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('Processing runs retain their execution history.'));
    }

    /** @return BelongsTo<WarehouseDatasetVersion, $this> */
    public function input(): BelongsTo
    {
        return $this->belongsTo(WarehouseDatasetVersion::class, 'warehouse_dataset_version_id');
    }
}
