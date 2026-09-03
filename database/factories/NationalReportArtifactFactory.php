<?php

namespace Database\Factories;

use App\Enums\NationalReportArtifactStatus;
use App\Models\NationalReportArtifact;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NationalReportArtifact>
 */
class NationalReportArtifactFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'report_id' => (string) fake()->uuid(),
            'country_code' => config('health_financing.instance.country_code'),
            'statistical_release_package_id' => StatisticalReleasePackage::factory(),
            'release_manifest' => [],
            'template_version' => 'national-report-v1',
            'checksum' => hash('sha256', fake()->sentence()),
            'created_by_user_id' => User::factory(),
            'status' => NationalReportArtifactStatus::Draft,
            'storage_identity' => 'reports/'.fake()->uuid().'.pdf',
            'failure_reason' => null,
            'generated_at' => now(),
            'published_at' => null,
            'withdrawn_at' => null,
        ];
    }
}
