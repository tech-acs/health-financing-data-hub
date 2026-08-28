<?php

namespace App\Models;

use App\Enums\DisclosureClearanceDecision;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\DisclosureClearanceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DisclosureClearance extends Model
{
    /** @use HasFactory<DisclosureClearanceFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['clearance_id', 'country_code', 'artifact_type', 'artifact_id', 'output_type', 'output_id', 'statistical_release_package_id', 'audience', 'assessment', 'source_terms', 'decision', 'transformation', 'limitations', 'reviewer_user_id', 'reviewed_at', 're_review_at', 'manifest_linkage'];

    protected static function booted(): void
    {
        static::updating(function (DisclosureClearance $clearance): void {
            if ($clearance->getRawOriginal('decision') !== DisclosureClearanceDecision::Pending->value || $clearance->getRawOriginal('decision') === $clearance->getAttribute('decision')) {
                throw new \LogicException('Disclosure clearance decisions are immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('Disclosure clearances cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['decision' => DisclosureClearanceDecision::class, 'assessment' => 'array', 'source_terms' => 'array', 'transformation' => 'array', 'limitations' => 'array', 'reviewed_at' => 'datetime', 're_review_at' => 'datetime', 'manifest_linkage' => 'array'];
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_user_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(StatisticalReleasePackage::class, 'statistical_release_package_id');
    }
}
