<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Database\Factories\PresentationDashboardKpiFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PresentationDashboardKpi extends Model
{
    /** @use HasFactory<PresentationDashboardKpiFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['country_code', 'statistical_release_package_id', 'derived_indicator_id', 'position', 'editorial_label', 'editorial_explanation', 'target', 'warning_threshold', 'target_scope', 'selected_by_user_id'];

    protected function casts(): array
    {
        return ['target' => 'decimal:8', 'warning_threshold' => 'decimal:8', 'position' => 'integer'];
    }

    /** @return BelongsTo<StatisticalReleasePackage, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(StatisticalReleasePackage::class, 'statistical_release_package_id');
    }

    /** @return BelongsTo<DerivedIndicator, $this> */
    public function indicator(): BelongsTo
    {
        return $this->belongsTo(DerivedIndicator::class, 'derived_indicator_id');
    }
}
