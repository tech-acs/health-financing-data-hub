<?php

namespace Database\Seeders;

use App\Enums\ReferenceInputDataType;
use App\Enums\ReferenceInputStatus;
use App\Models\ReferenceInput;
use App\Models\User;
use Illuminate\Database\Seeder;

class ReferenceInputSeeder extends Seeder
{
    public function run(?User $administrator = null): void
    {
        $countryCode = config('health_financing.instance.country_code');

        if ($countryCode !== 'ETH') {
            return;
        }

        $administrator ??= User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', 'administrator'))
            ->first();

        if ($administrator === null) {
            return;
        }

        foreach ($this->referenceData() as $referenceData) {
            ReferenceInput::query()->updateOrCreate(
                [
                    'country_code' => $countryCode,
                    'series_key' => $referenceData['series_key'],
                    'period' => $referenceData['period'],
                    'version' => $referenceData['version'],
                ],
                [
                    ...$referenceData,
                    'country_code' => $countryCode,
                    'status' => ReferenceInputStatus::Approved,
                    'created_by_user_id' => $administrator->id,
                    'reviewer_user_id' => $administrator->id,
                    'approver_user_id' => $administrator->id,
                    'approved_at' => now(),
                ],
            );
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function referenceData(): array
    {
        return [
            [
                'reference_id' => '11111111-1111-4111-8111-111111111111',
                'series_key' => 'GDP_CURRENT_ETB',
                'label' => 'Gross domestic product, current prices',
                'source_name' => 'Ethiopian Statistics Service',
                'source_path' => 'National accounts, gross domestic product release',
                'vintage' => '2026-01',
                'period' => '2024',
                'value' => 1000000,
                'unit' => 'ETB',
                'currency_basis' => 'current prices',
                'data_type' => ReferenceInputDataType::Reported,
                'checksum' => hash('sha256', 'GDP_CURRENT_ETB|2024|1000000|reference-v1'),
                'lineage' => ['source_document' => 'national-accounts-gdp-2024', 'retrieved_at' => '2026-01'],
                'approval_context' => ['review_notes' => 'Approved reference data for indicator calculations.'],
                'version' => 'reference-v1',
            ],
            [
                'reference_id' => '22222222-2222-4222-8222-222222222222',
                'series_key' => 'GOVERNMENT_EXPENDITURE_ETB',
                'label' => 'Total government expenditure, current prices',
                'source_name' => 'Ministry of Finance',
                'source_path' => 'Government expenditure report, 2024 fiscal year',
                'vintage' => '2026-01',
                'period' => '2024',
                'value' => 1000000,
                'unit' => 'ETB',
                'currency_basis' => 'current prices',
                'data_type' => ReferenceInputDataType::Reported,
                'checksum' => hash('sha256', 'GOVERNMENT_EXPENDITURE_ETB|2024|1000000|reference-v1'),
                'lineage' => ['source_document' => 'government-expenditure-2024', 'retrieved_at' => '2026-01'],
                'approval_context' => ['review_notes' => 'Approved reference data for indicator calculations.'],
                'version' => 'reference-v1',
            ],
            [
                'reference_id' => '33333333-3333-4333-8333-333333333333',
                'series_key' => 'POPULATION_PERSONS',
                'label' => 'Mid-year population',
                'source_name' => 'Ethiopian Statistics Service',
                'source_path' => 'Population estimate release, 2024',
                'vintage' => '2026-01',
                'period' => '2024',
                'value' => 1000000,
                'unit' => 'persons',
                'currency_basis' => null,
                'data_type' => ReferenceInputDataType::Reported,
                'checksum' => hash('sha256', 'POPULATION_PERSONS|2024|1000000|reference-v1'),
                'lineage' => ['source_document' => 'population-estimate-2024', 'retrieved_at' => '2026-01'],
                'approval_context' => ['review_notes' => 'Approved reference data for indicator calculations.'],
                'version' => 'reference-v1',
            ],
        ];
    }
}
