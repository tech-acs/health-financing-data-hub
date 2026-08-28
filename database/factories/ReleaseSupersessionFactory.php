<?php

namespace Database\Factories;

use App\Models\ReleaseSupersession;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ReleaseSupersession>
 */
class ReleaseSupersessionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'supersession_id' => (string) Str::uuid(),
            'superseded_package_id' => StatisticalReleasePackage::factory(),
            'replacement_package_id' => StatisticalReleasePackage::factory(),
            'country_code' => config('health_financing.instance.country_code'),
            'reference_period' => '2024',
            'reason' => 'Material source correction.',
            'affected_scope' => ['geography' => 'national'],
            'old_manifest' => [],
            'new_manifest' => [],
            'impact' => ['release_outputs' => 'replacement required'],
            'affected_dependencies' => [],
            'reviewer_user_id' => User::factory(),
            'effective_at' => now(),
        ];
    }
}
