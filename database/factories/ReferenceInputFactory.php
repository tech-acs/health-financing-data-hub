<?php

namespace Database\Factories;

use App\Enums\ReferenceInputDataType;
use App\Enums\ReferenceInputStatus;
use App\Models\ReferenceInput;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ReferenceInput>
 */
class ReferenceInputFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reference_id' => (string) Str::uuid(),
            'country_code' => config('health_financing.instance.country_code'),
            'series_key' => 'GDP_CURRENT_ETB',
            'label' => 'Gross domestic product, current prices',
            'source_name' => 'Ethiopian Statistics Service',
            'source_path' => 'https://example.test/ess/gdp/2024',
            'vintage' => '2026-01',
            'period' => '2024',
            'value' => 1000000,
            'unit' => 'ETB',
            'currency_basis' => 'current prices',
            'data_type' => ReferenceInputDataType::Reported,
            'checksum' => hash('sha256', 'reference-input'),
            'lineage' => ['source_document' => 'ess-gdp-2024', 'retrieved_at' => '2026-08-13'],
            'approval_context' => ['review_notes' => 'Pending review'],
            'status' => ReferenceInputStatus::Draft,
            'version' => 'reference-v1',
            'created_by_user_id' => User::factory(),
            'release_context' => '2026.2',
        ];
    }
}
