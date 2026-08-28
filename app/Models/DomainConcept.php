<?php

namespace App\Models;

use App\Enums\DomainConceptDomain;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\DomainConceptFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DomainConcept extends Model
{
    /** @use HasFactory<DomainConceptFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['country_code', 'domain', 'code', 'name', 'description', 'is_active'];

    protected function casts(): array
    {
        return ['domain' => DomainConceptDomain::class, 'is_active' => 'boolean'];
    }
}
