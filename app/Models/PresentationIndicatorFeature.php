<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Database\Factories\PresentationIndicatorFeatureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PresentationIndicatorFeature extends Model
{
    /** @use HasFactory<PresentationIndicatorFeatureFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['country_code', 'statistical_release_package_id', 'derived_indicator_id', 'selected_by_user_id'];

    public function package(): BelongsTo
    {
        return $this->belongsTo(StatisticalReleasePackage::class, 'statistical_release_package_id');
    }

    public function indicator(): BelongsTo
    {
        return $this->belongsTo(DerivedIndicator::class, 'derived_indicator_id');
    }
}
