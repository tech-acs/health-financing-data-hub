<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Database\Factories\SourceOwnerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SourceOwner extends Model
{
    /** @use HasFactory<SourceOwnerFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['country_code', 'source_owner_type_id', 'name', 'contact', 'provenance_uri', 'evidence_reference'];

    public function type(): BelongsTo
    {
        return $this->belongsTo(SourceOwnerType::class, 'source_owner_type_id');
    }

    public function grants(): HasMany
    {
        return $this->hasMany(SourceAuthorizationGrant::class);
    }

    public function dataSources(): HasMany
    {
        return $this->hasMany(DataSource::class, 'source_owner_id');
    }
}
