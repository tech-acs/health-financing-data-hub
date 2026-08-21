<?php

namespace App\Models;

use Database\Factories\DataSourceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DataSource extends Model
{
    /** @use HasFactory<DataSourceFactory> */
    use HasFactory;

    protected $fillable = [
        'data_source_id', 'source_owner_id', 'country_code', 'code', 'name', 'type', 'description', 'status',
        'contact', 'provenance_uri',
    ];

    public function provider(): BelongsTo
    {
        return $this->belongsTo(SourceOwner::class, 'source_owner_id');
    }

    public function authorizationGrants(): HasMany
    {
        return $this->hasMany(SourceAuthorizationGrant::class);
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(SourceSubmission::class);
    }

    public function ingestionPipelines(): HasMany
    {
        return $this->hasMany(SourceIngestionPipeline::class);
    }

    public function mappingRules(): HasMany
    {
        return $this->hasMany(SourceMappingRule::class);
    }
}
