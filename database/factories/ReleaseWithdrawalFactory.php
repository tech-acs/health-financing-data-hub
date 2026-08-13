<?php

namespace Database\Factories;

use App\Models\ReleaseWithdrawal;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ReleaseWithdrawal>
 */
class ReleaseWithdrawalFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'withdrawal_id' => (string) Str::uuid(), 'package_id' => StatisticalReleasePackage::factory(), 'country_code' => config('health_financing.instance.country_code'), 'reference_period' => '2024', 'reason' => 'Integrity risk.', 'scope' => ['geography' => 'national'], 'manifest' => [], 'affected_dependencies' => [], 'reviewer_user_id' => User::factory(), 'approver_user_id' => User::factory(), 'effective_at' => now(),
        ];
    }
}
