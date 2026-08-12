<?php

namespace App\Models;

use Database\Factories\SourceOwnerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SourceOwner extends Model
{
    /** @use HasFactory<SourceOwnerFactory> */
    use HasFactory;

    protected $fillable = ['country_code', 'owner_type', 'name', 'contact', 'provenance_uri', 'evidence_reference'];

    public function grants(): HasMany
    {
        return $this->hasMany(SourceAuthorizationGrant::class);
    }
}
