<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Carbon\Carbon;
use Database\Factories\GhedExportProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GhedExportProfile extends Model
{
    /** @use HasFactory<GhedExportProfileFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['profile_id', 'country_code', 'name', 'version', 'source', 'edition', 'effective_from', 'effective_until', 'statistical_release_package_id', 'sha_account_id', 'questionnaire_identity', 'questionnaire_checksum', 'required_cells', 'mappings', 'status', 'created_by_user_id', 'supersedes_id', 'activated_at'];

    protected static function booted(): void
    {
        static::updating(function (GhedExportProfile $profile): void {
            if ($profile->getRawOriginal('status') === 'ACTIVE') {
                throw new \LogicException('Active GHED export profiles are immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('GHED export profiles cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['required_cells' => 'array', 'mappings' => 'array', 'effective_from' => 'date', 'effective_until' => 'date', 'activated_at' => 'datetime'];
    }

    /** @return list<string> */
    public function requiredCellDefinitions(): array
    {
        $cells = $this->getAttribute('required_cells');

        return is_array($cells) ? array_values(array_filter($cells, 'is_string')) : [];
    }

    /** @return list<array<string, mixed>> */
    public function mappingDefinitions(): array
    {
        $mappings = $this->getAttribute('mappings');

        return is_array($mappings) ? array_values(array_filter($mappings, 'is_array')) : [];
    }

    public function effectiveFromDate(): Carbon
    {
        return Carbon::parse((string) $this->getAttribute('effective_from'));
    }

    public function effectiveUntilDate(): Carbon
    {
        return Carbon::parse((string) $this->getAttribute('effective_until'));
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function releasePackage(): BelongsTo
    {
        return $this->belongsTo(StatisticalReleasePackage::class, 'statistical_release_package_id');
    }

    public function shaAccount(): BelongsTo
    {
        return $this->belongsTo(ShaAccount::class, 'sha_account_id');
    }

    public function supersededProfile(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }
}
