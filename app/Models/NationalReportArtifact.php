<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Database\Factories\NationalReportArtifactFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NationalReportArtifact extends Model
{
    /** @use HasFactory<NationalReportArtifactFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['report_id', 'country_code', 'statistical_release_package_id', 'national_report_template_id', 'release_manifest', 'template_version', 'template_snapshot', 'checksum', 'created_by_user_id', 'status', 'storage_identity', 'failure_reason', 'generated_at'];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('National report artifacts are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('National report artifacts cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['release_manifest' => 'array', 'template_snapshot' => 'array', 'generated_at' => 'datetime'];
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
}
