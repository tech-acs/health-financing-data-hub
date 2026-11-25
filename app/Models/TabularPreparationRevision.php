<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Database\Factories\TabularPreparationRevisionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** @property array<string, mixed> $configuration */
class TabularPreparationRevision extends Model
{
    /** @use HasFactory<TabularPreparationRevisionFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['country_code', 'warehouse_dataset_series_id', 'reference_version_id', 'created_by_user_id', 'name', 'status', 'schema_version', 'content_hash', 'configuration'];

    protected function casts(): array
    {
        return ['configuration' => 'array', 'schema_version' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $revision): void {
            if ($revision->getRawOriginal('status') !== 'DRAFT') {
                throw new \LogicException('Available preparation revisions are immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('Preparation revision history is retained.'));
    }
}
