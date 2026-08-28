<?php

namespace Database\Factories;

use App\Enums\GeographyLevel;
use App\Models\Geography;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Geography> */
class GeographyFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->city();

        return ['country_code' => config('health_financing.instance.country_code'), 'code' => Str::snake($name), 'name' => $name, 'level' => GeographyLevel::Region, 'parent_id' => null, 'is_active' => true];
    }
}
