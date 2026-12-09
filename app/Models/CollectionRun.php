<?php

namespace App\Models;

use App\Enums\CollectionRunStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\CollectionRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CollectionRun extends Model
{
    /** @use HasFactory<CollectionRunFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = [
        'country_code', 'data_source_id', 'source_ingestion_pipeline_id',
        'source_authorization_grant_id', 'attempted_by_user_id', 'warehouse_dataset_version_id',
        'source_submission_id', 'channel', 'status', 'scope', 'checksum',
        'failure_code', 'started_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => CollectionRunStatus::class,
            'scope' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $run): void {
            if ($run->getRawOriginal('status') !== CollectionRunStatus::Running->value
                || array_diff(array_keys($run->getDirty()), [
                    'status', 'warehouse_dataset_version_id', 'source_submission_id', 'checksum',
                    'failure_code', 'completed_at', 'updated_at',
                ]) !== []) {
                throw new \LogicException('Completed collection runs and their pinned inputs are immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('Collection runs retain their execution history.'));
    }

    /** @return BelongsTo<DataSource, $this> */
    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    /** @return BelongsTo<SourceIngestionPipeline, $this> */
    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(SourceIngestionPipeline::class, 'source_ingestion_pipeline_id');
    }

    /** @return BelongsTo<WarehouseDatasetVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(WarehouseDatasetVersion::class, 'warehouse_dataset_version_id');
    }

    /** @return BelongsTo<SourceSubmission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(SourceSubmission::class);
    }
}
