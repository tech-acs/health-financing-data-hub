<?php

namespace Database\Factories;

use App\Enums\SourceMappingRuleStatus;
use App\Models\DataSource;
use App\Models\SourceMappingRule;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SourceMappingRule>
 */
class SourceMappingRuleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'rule_id' => (string) Str::uuid(),
            'data_source_id' => DataSource::factory()->state(['code' => 'IFMIS']),
            'country_code' => config('health_financing.instance.country_code'),
            'source_system' => 'IFMIS',
            'source_code' => 'MED-001',
            'source_label' => 'Hospital medicines',
            'icha_dimensions' => ['HC' => 'HC.5.1'],
            'expenditure_type' => 'CURRENT',
            'split_ratio' => 1,
            'split_basis' => null,
            'status' => SourceMappingRuleStatus::Approved,
            'version' => 'cross-walk-v1',
            'created_by_user_id' => User::factory()->instanceAdministrator(),
            'approved_by_user_id' => null,
            'effective_from' => '2024-01-01',
            'effective_until' => '2026-12-31',
            'retired_at' => null,
        ];
    }
}
