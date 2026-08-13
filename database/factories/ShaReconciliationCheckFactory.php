<?php

namespace Database\Factories;

use App\Enums\ShaReconciliationStatus;
use App\Models\ShaAccount;
use App\Models\ShaReconciliationCheck;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShaReconciliationCheck>
 */
class ShaReconciliationCheckFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sha_account_id' => ShaAccount::factory(), 'check_type' => 'account_total_consistency', 'expected_value' => 1000000, 'actual_value' => 1000000, 'difference' => 0, 'status' => ShaReconciliationStatus::Pass, 'details' => ['read_only' => true],
        ];
    }
}
