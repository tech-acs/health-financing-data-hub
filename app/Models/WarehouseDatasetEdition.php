<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WarehouseDatasetEdition extends Model
{
    protected $fillable = ['warehouse_dataset_series_id', 'coverage', 'current_version_id'];

    /** @return BelongsTo<WarehouseDatasetSeries, $this> */
    public function series(): BelongsTo
    {
        return $this->belongsTo(WarehouseDatasetSeries::class, 'warehouse_dataset_series_id');
    }

    /** @return HasMany<WarehouseDatasetVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(WarehouseDatasetVersion::class);
    }

    /** @return BelongsTo<WarehouseDatasetVersion, $this> */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(WarehouseDatasetVersion::class, 'current_version_id');
    }
}
