<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $code
 * @property string $title
 * @property int $level
 * @property bool $is_selectable
 */
class IchaCode extends Model
{
    use HasFactory;

    protected $fillable = [
        'icha_classification_id', 'code', 'title', 'level', 'parent_code', 'is_selectable', 'source_reference',
    ];

    protected function casts(): array
    {
        return ['is_selectable' => 'boolean'];
    }

    /** @return BelongsTo<IchaClassification, $this> */
    public function classification(): BelongsTo
    {
        return $this->belongsTo(IchaClassification::class, 'icha_classification_id');
    }

    public function scopeSelectable(Builder $query): Builder
    {
        return $query->where('is_selectable', true);
    }
}
