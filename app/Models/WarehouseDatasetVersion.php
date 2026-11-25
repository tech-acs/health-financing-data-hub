<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property array{concept?: string, period?: string, geography?: string}|null $authorized_scope */
class WarehouseDatasetVersion extends Model
{
    use HasInstanceScope;

    protected $fillable = ['warehouse_dataset_edition_id', 'source_ingestion_pipeline_id', 'source_authorization_grant_id', 'collected_by_user_id', 'country_code', 'version_number', 'status', 'format', 'original_filename', 'provenance_uri', 'file_path', 'checksum', 'preview', 'findings', 'pipeline_manifest', 'authorized_scope'];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Warehouse dataset versions are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('Warehouse dataset versions are immutable.'));
    }

    protected function casts(): array
    {
        return ['preview' => 'array', 'findings' => 'array', 'pipeline_manifest' => 'array', 'authorized_scope' => 'array'];
    }

    public function storageDisk(): string
    {
        return $this->getAttribute('pipeline_manifest')['storage_disk']
            ?? ($this->source_authorization_grant_id === null ? 'local' : config('filesystems.default'));
    }

    /** @return BelongsTo<WarehouseDatasetEdition, $this> */
    public function edition(): BelongsTo
    {
        return $this->belongsTo(WarehouseDatasetEdition::class, 'warehouse_dataset_edition_id');
    }

    /** @return BelongsTo<SourceAuthorizationGrant, $this> */
    public function grant(): BelongsTo
    {
        return $this->belongsTo(SourceAuthorizationGrant::class, 'source_authorization_grant_id');
    }
}
