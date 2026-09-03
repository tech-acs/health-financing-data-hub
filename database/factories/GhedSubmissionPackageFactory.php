<?php

namespace Database\Factories;

use App\Models\GhedExportProfile;
use App\Models\GhedSubmissionPackage;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GhedSubmissionPackage>
 */
class GhedSubmissionPackageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['package_id' => fake()->uuid(), 'country_code' => config('health_financing.instance.country_code'), 'statistical_release_package_id' => StatisticalReleasePackage::factory(), 'ghed_export_profile_id' => GhedExportProfile::factory(), 'release_version' => 'release-v1', 'profile_version' => '2024-v1', 'release_manifest' => ['package_version' => 'release-v1'], 'profile_snapshot' => [], 'mapping_report' => [], 'checksum' => hash('sha256', fake()->sentence()), 'storage_identity' => 'ghed-submissions/'.fake()->uuid().'.zip', 'status' => 'GENERATED', 'failure_reason' => null, 'created_by_user_id' => User::factory(), 'generated_at' => now()];
    }
}
