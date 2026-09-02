<?php

namespace Database\Factories;

use App\Enums\PresentationModule;
use App\Models\PresentationModuleFeature;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PresentationModuleFeature>
 */
class PresentationModuleFeatureFactory extends Factory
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
            'module' => PresentationModule::ExecutivePolicyDashboard,
            'statistical_release_package_id' => StatisticalReleasePackage::factory(),
            'selected_by_user_id' => User::factory(),
            'position' => 0,
        ];
    }
}
