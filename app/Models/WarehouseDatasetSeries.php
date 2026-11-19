<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WarehouseDatasetSeries extends Model
{
    use HasInstanceScope;

    protected $table = 'warehouse_dataset_series';

    protected $fillable = ['data_source_id', 'country_code', 'name'];

    /** @return BelongsTo<DataSource, $this> */
    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    public function editions(): HasMany
    {
        return $this->hasMany(WarehouseDatasetEdition::class);
    }
}
