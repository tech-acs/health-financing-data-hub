<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Database\Factories\ReleaseWithdrawalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReleaseWithdrawal extends Model
{
    /** @use HasFactory<ReleaseWithdrawalFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['withdrawal_id', 'package_id', 'country_code', 'reference_period', 'reason', 'scope', 'manifest', 'affected_dependencies', 'reviewer_user_id', 'approver_user_id', 'effective_at'];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Release withdrawal records are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('Release withdrawal records cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['scope' => 'array', 'manifest' => 'array', 'affected_dependencies' => 'array', 'effective_at' => 'datetime'];
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(StatisticalReleasePackage::class, 'package_id');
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
