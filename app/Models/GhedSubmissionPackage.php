<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Database\Factories\GhedSubmissionPackageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GhedSubmissionPackage extends Model
{
    /** @use HasFactory<GhedSubmissionPackageFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['package_id', 'country_code', 'statistical_release_package_id', 'ghed_export_profile_id', 'release_version', 'profile_version', 'release_manifest', 'profile_snapshot', 'mapping_report', 'checksum', 'storage_identity', 'status', 'failure_reason', 'created_by_user_id', 'generated_at'];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('GHED submission packages are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('GHED submission packages cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['release_manifest' => 'array', 'profile_snapshot' => 'array', 'mapping_report' => 'array', 'generated_at' => 'datetime'];
    }

    public function releasePackage(): BelongsTo
    {
        return $this->belongsTo(StatisticalReleasePackage::class, 'statistical_release_package_id');
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(GhedExportProfile::class, 'ghed_export_profile_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
