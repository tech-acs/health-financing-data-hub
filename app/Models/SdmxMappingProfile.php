<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Database\Factories\SdmxMappingProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SdmxMappingProfile extends Model
{
    /** @use HasFactory<SdmxMappingProfileFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['profile_id', 'country_code', 'name', 'version', 'mapping', 'codelists', 'status', 'created_by_user_id', 'activated_at'];

    protected function casts(): array
    {
        return ['mapping' => 'array', 'codelists' => 'array', 'activated_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function mappingDefinition(): array
    {
        $mapping = $this->getAttribute('mapping');

        return is_array($mapping) ? $mapping : [];
    }

    /** @return array<string, mixed> */
    public function codelistDefinitions(): array
    {
        $codelists = $this->getAttribute('codelists');

        return is_array($codelists) ? $codelists : [];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
