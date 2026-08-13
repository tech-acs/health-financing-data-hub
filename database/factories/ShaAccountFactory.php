<?php

namespace Database\Factories;

use App\Enums\ShaAccountStatus;
use App\Models\ShaAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ShaAccount>
 */
class ShaAccountFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'account_id' => (string) Str::uuid(), 'country_code' => 'ETH', 'period' => '2024', 'geography' => 'national', 'grain' => 'national_total', 'version' => 'sha-account-v1', 'status' => ShaAccountStatus::Draft, 'method_version' => 'sha-account-method-v1', 'created_by_user_id' => User::factory(), 'reviewer_user_id' => null, 'approver_user_id' => null, 'source_lineage' => [], 'mapping_lineage' => [],
        ];
    }
}
