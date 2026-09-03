<?php

namespace App\Models;

use App\Enums\NationalReportArtifactStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\NationalReportArtifactFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NationalReportArtifact extends Model
{
    /** @use HasFactory<NationalReportArtifactFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['report_id', 'country_code', 'statistical_release_package_id', 'national_report_template_id', 'release_manifest', 'template_version', 'template_snapshot', 'checksum', 'created_by_user_id', 'approval_work_id', 'published_by_user_id', 'withdrawn_by_user_id', 'status', 'storage_identity', 'failure_reason', 'generated_at', 'published_at', 'withdrawn_at'];

    protected static function booted(): void
    {
        static::updating(function (NationalReportArtifact $artifact): void {
            $immutable = ['report_id', 'country_code', 'statistical_release_package_id', 'national_report_template_id', 'release_manifest', 'template_version', 'template_snapshot', 'checksum', 'created_by_user_id', 'storage_identity', 'generated_at'];
            if (array_intersect(array_keys($artifact->getDirty()), $immutable) !== []) {
                throw new \LogicException('Generated national report content is immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('National report artifacts cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['release_manifest' => 'array', 'template_snapshot' => 'array', 'status' => NationalReportArtifactStatus::class, 'generated_at' => 'datetime', 'published_at' => 'datetime', 'withdrawn_at' => 'datetime'];
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(StatisticalReleasePackage::class, 'statistical_release_package_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(NationalReportTemplate::class, 'national_report_template_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function lifecycleEvents(): HasMany
    {
        return $this->hasMany(NationalReportLifecycleEvent::class);
    }

    /** @return BelongsTo<ApprovalWork, $this> */
    public function approvalWork(): BelongsTo
    {
        return $this->belongsTo(ApprovalWork::class);
    }
}
