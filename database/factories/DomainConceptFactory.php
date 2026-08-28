<?php

namespace Database\Factories;

use App\Enums\DomainConceptDomain;
use App\Models\DomainConcept;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<DomainConcept> */
class DomainConceptFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->words(3, true);

        return [
            'country_code' => config('health_financing.instance.country_code'),
            'domain' => DomainConceptDomain::HealthExpenditure,
            'code' => Str::snake($name),
            'name' => Str::title($name),
            'description' => null,
            'is_active' => true,
        ];
    }
}
