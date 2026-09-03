<?php

namespace App\Models;

use Database\Factories\NationalReportLifecycleEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NationalReportLifecycleEvent extends Model
{
    /** @use HasFactory<NationalReportLifecycleEventFactory> */
    use HasFactory;

    protected $fillable = ['national_report_artifact_id', 'actor_user_id', 'country_code', 'from_status', 'to_status', 'reason', 'affected_scope', 'replacement_artifact_id', 'effective_at'];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('National report lifecycle events are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('National report lifecycle events cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['affected_scope' => 'array', 'effective_at' => 'datetime'];
    }

    public function artifact(): BelongsTo
    {
        return $this->belongsTo(NationalReportArtifact::class, 'national_report_artifact_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
