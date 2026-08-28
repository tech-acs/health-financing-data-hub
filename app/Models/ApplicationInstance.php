<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $instance_id
 * @property string $country_code
 */
class ApplicationInstance extends Model
{
    protected $fillable = [
        'instance_id',
        'country_code',
        'instance_name',
        'default_locale',
        'timezone',
        'currency_code',
        'fiscal_year_start_month',
        'installed_at',
    ];

    protected function casts(): array
    {
        return [
            'fiscal_year_start_month' => 'integer',
            'installed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $instance): void {
            foreach (['instance_id', 'country_code', 'installed_at'] as $attribute) {
                if ($instance->isDirty($attribute)) {
                    throw new \LogicException('Installation identity is immutable.');
                }
            }
        });
    }
}
