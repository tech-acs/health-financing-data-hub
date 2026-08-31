<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Database\Factories\DataSourceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class DataSource extends Model
{
    /** @use HasFactory<DataSourceFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected static function booted(): void
    {
        static::creating(function (DataSource $dataSource): void {
            if (filled($dataSource->code)) {
                return;
            }

            $baseCode = Str::upper(Str::slug($dataSource->name, '_')) ?: 'SOURCE_SYSTEM';
            $code = Str::limit($baseCode, 100, '');
            $suffix = 1;

            while (static::query()
                ->where('country_code', $dataSource->country_code)
                ->where('source_owner_id', $dataSource->source_owner_id)
                ->where('code', $code)
                ->exists()) {
                $suffix++;
                $code = Str::limit($baseCode, 100 - mb_strlen((string) $suffix) - 1, '').'_'.$suffix;
            }

            $dataSource->code = $code;
        });
    }

    protected $fillable = [
        'data_source_id', 'source_owner_id', 'country_code', 'code', 'name', 'description', 'status',
        'contact', 'provenance_uri',
    ];

    /** @return BelongsTo<SourceOwner, $this> */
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

    /** @return HasMany<SourceIngestionPipeline, $this> */
    public function ingestionPipelines(): HasMany
    {
        return $this->hasMany(SourceIngestionPipeline::class);
    }

    public function mappingRules(): HasMany
    {
        return $this->hasMany(SourceMappingRule::class);
    }
}
