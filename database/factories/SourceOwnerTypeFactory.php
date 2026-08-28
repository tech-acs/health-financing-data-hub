<?php

namespace Database\Factories;

use App\Models\SourceOwnerType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SourceOwnerType>
 */
class SourceOwnerTypeFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->unique()->words(2, true);

        return [
            'name' => str($name)->headline()->toString(),
            'description' => fake()->sentence(),
            'is_active' => true,
        ];
    }
}
