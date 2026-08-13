<?php

namespace Database\Factories;

use App\Enums\ShaAdjustmentStatus;
use App\Models\ShaAccount;
use App\Models\ShaBalancingAdjustment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShaBalancingAdjustment>
 */
class ShaBalancingAdjustmentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sha_account_id' => ShaAccount::factory(), 'value' => 1000, 'method' => 'Pro-rata reconciliation gap', 'assumptions' => 'Gap is distributed using reported expenditure shares.', 'reliability' => 'medium', 'status' => ShaAdjustmentStatus::Pending, 'reviewer_user_id' => User::factory(), 'approver_user_id' => null, 'approval_work_id' => null, 'lineage' => [], 'approved_at' => null,
        ];
    }
}
