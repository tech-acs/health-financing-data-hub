<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Database\Factories\SavedIndicatorExplorerQueryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property array<string, mixed> $filters */
class SavedIndicatorExplorerQuery extends Model
{
    /** @use HasFactory<SavedIndicatorExplorerQueryFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['user_id', 'country_code', 'name', 'filters'];

    protected function casts(): array
    {
        return ['filters' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
