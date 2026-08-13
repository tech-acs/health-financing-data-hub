<?php

namespace Database\Factories;

use App\Enums\ShaQualitySeverity;
use App\Models\ShaAccount;
use App\Models\ShaAccountQualityFinding;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShaAccountQualityFinding>
 */
class ShaAccountQualityFindingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sha_account_id' => ShaAccount::factory(), 'code' => 'reconciliation_failed', 'severity' => ShaQualitySeverity::Critical, 'message' => 'Reconciliation failed.', 'scope' => ['period' => '2024'], 'details' => [], 'resolved' => false,
        ];
    }
}
