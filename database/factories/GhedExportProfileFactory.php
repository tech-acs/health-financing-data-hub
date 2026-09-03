<?php

namespace Database\Factories;

use App\Models\GhedExportProfile;
use App\Models\ShaAccount;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GhedExportProfile>
 */
class GhedExportProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'profile_id' => (string) fake()->uuid(),
            'country_code' => config('health_financing.instance.country_code'),
            'name' => 'WHO GHED questionnaire',
            'version' => '2024-v1',
            'source' => 'WHO GHED',
            'edition' => '2024',
            'effective_from' => '2024-01-01',
            'effective_until' => '2024-12-31',
            'statistical_release_package_id' => StatisticalReleasePackage::factory(),
            'sha_account_id' => ShaAccount::factory(),
            'questionnaire_identity' => 'ghed-questionnaires/fake.xlsx',
            'questionnaire_checksum' => hash('sha256', 'fake questionnaire'),
            'required_cells' => ['A1', 'A2', 'TOTAL'],
            'mappings' => [],
            'status' => 'DRAFT',
            'created_by_user_id' => User::factory(),
            'supersedes_id' => null,
            'activated_at' => null,
        ];
    }
}
