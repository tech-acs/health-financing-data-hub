<?php

namespace App\Models;

use Database\Factories\DiseaseCodeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiseaseCode extends Model
{
    /** @use HasFactory<DiseaseCodeFactory> */
    use HasFactory;

    protected $fillable = ['disease_classification_id', 'code', 'title', 'level', 'parent_code', 'is_selectable', 'source_reference'];

    protected function casts(): array
    {
        return ['is_selectable' => 'boolean'];
    }

    public function classification(): BelongsTo
    {
        return $this->belongsTo(DiseaseClassification::class, 'disease_classification_id');
    }

    public function scopeSelectable(Builder $query): Builder
    {
        return $query->where('is_selectable', true);
    }
}
