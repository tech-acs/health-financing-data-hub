<?php

namespace App\Models;

use Database\Factories\SourceOwnerTypeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SourceOwnerType extends Model
{
    /** @use HasFactory<SourceOwnerTypeFactory> */
    use HasFactory;

    protected $fillable = ['name', 'description', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return HasMany<SourceOwner, $this> */
    public function owners(): HasMany
    {
        return $this->hasMany(SourceOwner::class, 'source_owner_type_id');
    }
}
