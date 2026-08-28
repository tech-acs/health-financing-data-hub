<?php

namespace App\Models;

use App\Enums\GeographyLevel;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\GeographyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Geography extends Model
{
    /** @use HasFactory<GeographyFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['country_code', 'code', 'name', 'level', 'parent_id', 'is_active'];

    protected function casts(): array
    {
        return ['level' => GeographyLevel::class, 'is_active' => 'boolean'];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}
