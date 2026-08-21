<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IchaClassification extends Model
{
    use HasFactory;

    protected $fillable = [
        'dimension', 'version', 'title', 'source_name', 'source_uri', 'source_published_year',
        'verification_status', 'verified_at', 'notes',
    ];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime'];
    }

    public function codes(): HasMany
    {
        return $this->hasMany(IchaCode::class)->orderBy('code');
    }

    public function isVerified(): bool
    {
        return $this->verification_status === 'VERIFIED';
    }
}
