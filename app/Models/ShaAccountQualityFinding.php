<?php

namespace App\Models;

use App\Enums\ShaQualitySeverity;
use Database\Factories\ShaAccountQualityFindingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShaAccountQualityFinding extends Model
{
    /** @use HasFactory<ShaAccountQualityFindingFactory> */
    use HasFactory;

    protected $fillable = ['sha_account_id', 'code', 'severity', 'message', 'scope', 'details', 'resolved'];

    protected function casts(): array
    {
        return ['severity' => ShaQualitySeverity::class, 'scope' => 'array', 'details' => 'array', 'resolved' => 'boolean'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ShaAccount::class, 'sha_account_id');
    }
}
