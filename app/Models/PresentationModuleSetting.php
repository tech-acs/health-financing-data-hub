<?php

namespace App\Models;

use App\Enums\PresentationAccessLevel;
use App\Enums\PresentationModule;
use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PresentationModuleSetting extends Model
{
    use HasInstanceScope;

    protected $fillable = ['country_code', 'module', 'enabled', 'access_level', 'view_permission', 'featured_indicator_id', 'matrix_views', 'updated_by_user_id'];

    protected function casts(): array
    {
        return ['module' => PresentationModule::class, 'access_level' => PresentationAccessLevel::class, 'enabled' => 'boolean', 'matrix_views' => 'array'];
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }
}
