<?php

namespace App\Models;

use Database\Factories\ReleasePackageItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReleasePackageItem extends Model
{
    /** @use HasFactory<ReleasePackageItemFactory> */
    use HasFactory;

    protected $fillable = ['statistical_release_package_id', 'output_type', 'sha_account_id', 'derived_indicator_id', 'output_code', 'output_version', 'period', 'geography', 'disease_code', 'disease_classification_version', 'lineage'];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Release package manifest items are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('Release package manifest items are immutable.'));
    }

    protected function casts(): array
    {
        return ['lineage' => 'array'];
    }

    /** @return BelongsTo<StatisticalReleasePackage, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(StatisticalReleasePackage::class, 'statistical_release_package_id');
    }

    /** @return BelongsTo<ShaAccount, $this> */
    public function shaAccount(): BelongsTo
    {
        return $this->belongsTo(ShaAccount::class);
    }

    /** @return BelongsTo<DerivedIndicator, $this> */
    public function derivedIndicator(): BelongsTo
    {
        return $this->belongsTo(DerivedIndicator::class);
    }
}
