<?php

namespace Database\Factories;

use App\Enums\StatisticalReleasePackageStatus;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<StatisticalReleasePackage>
 */
class StatisticalReleasePackageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'package_id' => (string) Str::uuid(),
            'country_code' => config('health_financing.instance.country_code'),
            'reference_period' => '2024',
            'reference_periods' => ['2024'],
            'version' => 'release-v1',
            'scope' => ['geography' => 'national', 'grain' => 'national_total'],
            'is_partial' => false,
            'included_outputs' => [],
            'excluded_outputs' => [],
            'domain_gaps' => [],
            'quality_assessment' => ['status' => 'PASS'],
            'limitations' => [],
            'methods' => ['sha_method' => 'sha-account-method-v1'],
            'adjustments' => [],
            'provenance' => [],
            'dependency_manifest' => [],
            'status' => StatisticalReleasePackageStatus::Draft,
            'is_current' => false,
            'created_by_user_id' => User::factory(),
            'release_context' => '2026.2',
        ];
    }
}
