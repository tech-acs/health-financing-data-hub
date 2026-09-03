<?php

namespace Database\Factories;

use App\Models\DerivedIndicator;
use App\Models\PresentationDashboardKpi;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PresentationDashboardKpi>
 */
class PresentationDashboardKpiFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'country_code' => config('health_financing.instance.country_code'),
            'statistical_release_package_id' => StatisticalReleasePackage::factory(),
            'derived_indicator_id' => DerivedIndicator::factory(),
            'position' => 0,
            'editorial_label' => fake()->sentence(3),
            'editorial_explanation' => fake()->sentence(),
            'target' => 100,
            'warning_threshold' => 90,
            'target_scope' => 'national',
            'selected_by_user_id' => User::factory(),
        ];
    }
}
