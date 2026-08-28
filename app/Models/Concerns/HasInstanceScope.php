<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

trait HasInstanceScope
{
    protected static function bootHasInstanceScope(): void
    {
        static::addGlobalScope('instance', function (Builder $builder): void {
            $model = $builder->getModel();

            $builder->where(
                $model->qualifyColumn('country_code'),
                config('health_financing.instance.country_code'),
            );
        });

    }

    public function scopeWithoutInstanceScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope('instance');
    }
}
