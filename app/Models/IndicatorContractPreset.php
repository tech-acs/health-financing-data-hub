<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IndicatorContractPreset extends Model
{
    protected $fillable = [
        'code', 'version', 'title', 'domain', 'definition', 'numerator', 'denominator', 'unit', 'period',
        'source_path', 'calculation_method', 'quality_rules', 'limitations', 'dependency_requirements', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'quality_rules' => 'array',
            'limitations' => 'array',
            'dependency_requirements' => 'array',
            'is_active' => 'boolean',
        ];
    }
}
