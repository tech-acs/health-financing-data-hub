<?php

namespace App\Models;

use App\Enums\PresentationModule;
use Database\Factories\PresentationModuleFeatureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PresentationModuleFeature extends Model
{
    use Concerns\HasInstanceScope;

    /** @use HasFactory<PresentationModuleFeatureFactory> */
    use HasFactory;

    protected $fillable = ['country_code', 'module', 'statistical_release_package_id', 'selected_by_user_id', 'position'];

    protected function casts(): array
    {
        return ['module' => PresentationModule::class, 'position' => 'integer'];
    }

    /** @return BelongsTo<StatisticalReleasePackage, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(StatisticalReleasePackage::class, 'statistical_release_package_id');
    }

    /** @return BelongsTo<User, $this> */
    public function selector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'selected_by_user_id');
    }
}
