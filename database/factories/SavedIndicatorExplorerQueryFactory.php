<?php

namespace Database\Factories;

use App\Models\SavedIndicatorExplorerQuery;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SavedIndicatorExplorerQuery>
 */
class SavedIndicatorExplorerQueryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'country_code' => config('health_financing.instance.country_code'),
            'name' => fake()->sentence(3),
            'filters' => [],
        ];
    }
}
