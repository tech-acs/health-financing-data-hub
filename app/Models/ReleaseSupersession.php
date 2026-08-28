<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Database\Factories\ReleaseSupersessionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReleaseSupersession extends Model
{
    /** @use HasFactory<ReleaseSupersessionFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['supersession_id', 'superseded_package_id', 'replacement_package_id', 'country_code', 'reference_period', 'reason', 'affected_scope', 'old_manifest', 'new_manifest', 'impact', 'affected_dependencies', 'reviewer_user_id', 'approver_user_id', 'effective_at'];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Release supersession records are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('Release supersession records cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['affected_scope' => 'array', 'old_manifest' => 'array', 'new_manifest' => 'array', 'impact' => 'array', 'affected_dependencies' => 'array', 'effective_at' => 'datetime'];
    }

    public function supersededPackage(): BelongsTo
    {
        return $this->belongsTo(StatisticalReleasePackage::class, 'superseded_package_id');
    }

    public function replacementPackage(): BelongsTo
    {
        return $this->belongsTo(StatisticalReleasePackage::class, 'replacement_package_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_user_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_user_id');
    }
}
