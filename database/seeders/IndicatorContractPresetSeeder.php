<?php

namespace Database\Seeders;

use App\Models\IndicatorContractPreset;
use Illuminate\Database\Seeder;

class IndicatorContractPresetSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach ($this->presets() as $preset) {
            IndicatorContractPreset::query()->updateOrCreate(
                ['code' => $preset['code']],
                $preset,
            );
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function presets(): array
    {
        $commonQualityRules = ['requires_approved_sha_account' => true];

        return [
            [
                'code' => 'CHE_GDP', 'title' => 'Current health expenditure as % of GDP', 'domain' => 'Fiscal space', 'unit' => 'PERCENT',
                'definition' => 'Current health expenditure divided by gross domestic product.', 'numerator' => 'Approved SHA current health expenditure account.', 'denominator' => 'Approved GDP reference input.',
                'period' => 'annual', 'source_path' => 'WHO GHED plus national SHA account', 'calculation_method' => 'Divide the unrounded numerator by the approved denominator and multiply by 100.',
                'quality_rules' => [...$commonQualityRules, 'requires_approved_reference' => true], 'limitations' => ['statement' => 'Reference vintage may differ from the account period.'],
                'dependency_requirements' => [['type' => 'sha_account', 'label' => 'an approved SHA account'], ['type' => 'reference_input', 'label' => 'an approved reference input']],
            ],
            [
                'code' => 'GGHE_GGE', 'title' => 'Government health expenditure as % of government expenditure', 'domain' => 'Fiscal space', 'unit' => 'PERCENT',
                'definition' => 'Government health expenditure divided by total government expenditure.', 'numerator' => 'Approved government health expenditure SHA account.', 'denominator' => 'Approved government expenditure reference input.',
                'period' => 'annual', 'source_path' => 'National SHA account and government expenditure source', 'calculation_method' => 'Divide the unrounded numerator by the approved denominator and multiply by 100.',
                'quality_rules' => [...$commonQualityRules, 'requires_approved_reference' => true], 'limitations' => null,
                'dependency_requirements' => [['type' => 'sha_account', 'label' => 'an approved SHA account'], ['type' => 'reference_input', 'label' => 'an approved reference input']],
            ],
            [
                'code' => 'CHE_PC', 'title' => 'Current health expenditure per capita', 'domain' => 'Fiscal space', 'unit' => 'USD_PER_CAPITA',
                'definition' => 'Current health expenditure divided by population.', 'numerator' => 'Approved SHA current health expenditure account.', 'denominator' => 'Approved population reference input.',
                'period' => 'annual', 'source_path' => 'National SHA account and official population source', 'calculation_method' => 'Divide the unrounded numerator by the approved population denominator.',
                'quality_rules' => [...$commonQualityRules, 'requires_approved_reference' => true], 'limitations' => null,
                'dependency_requirements' => [['type' => 'sha_account', 'label' => 'an approved SHA account'], ['type' => 'reference_input', 'label' => 'an approved reference input']],
            ],
            [
                'code' => 'OOP_CHE', 'title' => 'Out-of-pocket expenditure as % of current health expenditure', 'domain' => 'Financial protection', 'unit' => 'PERCENT',
                'definition' => 'Out-of-pocket expenditure divided by current health expenditure.', 'numerator' => 'Approved out-of-pocket SHA account.', 'denominator' => 'Approved current health expenditure SHA account.',
                'period' => 'annual', 'source_path' => 'National SHA account', 'calculation_method' => 'Divide the unrounded numerator by the approved denominator and multiply by 100.',
                'quality_rules' => $commonQualityRules, 'limitations' => null,
                'dependency_requirements' => [['type' => 'sha_account', 'label' => 'an approved SHA account'], ['type' => 'sha_account', 'label' => 'a second approved SHA account']],
            ],
            [
                'code' => 'BUDGET_EXECUTION', 'title' => 'Budget execution', 'domain' => 'Efficiency', 'unit' => 'PERCENT',
                'definition' => 'Actual government health expenditure divided by the approved health budget.', 'numerator' => 'Approved actual expenditure SHA account.', 'denominator' => 'Approved health budget SHA account.',
                'period' => 'annual', 'source_path' => 'National budget and SHA accounts', 'calculation_method' => 'Divide the unrounded numerator by the approved denominator and multiply by 100.',
                'quality_rules' => $commonQualityRules, 'limitations' => null,
                'dependency_requirements' => [['type' => 'sha_account', 'label' => 'an approved SHA account'], ['type' => 'sha_account', 'label' => 'a second approved SHA account']],
            ],
            [
                'code' => 'WORKFORCE_POPULATION', 'title' => 'Health workforce per population', 'domain' => 'Resilience', 'unit' => 'PER_1000',
                'definition' => 'Health workforce divided by population, expressed per 1,000 people.', 'numerator' => 'Approved health workforce SHA or workforce account.', 'denominator' => 'Approved population reference input.',
                'period' => 'annual', 'source_path' => 'National workforce and population sources', 'calculation_method' => 'Divide the unrounded numerator by the approved population denominator and multiply by 1,000.',
                'quality_rules' => [...$commonQualityRules, 'requires_approved_reference' => true], 'limitations' => null,
                'dependency_requirements' => [['type' => 'sha_account', 'label' => 'an approved SHA account'], ['type' => 'reference_input', 'label' => 'an approved reference input']],
            ],
            [
                'code' => 'PREPAREDNESS_SPENDING', 'title' => 'Emergency preparedness spending', 'domain' => 'Resilience', 'unit' => 'CURRENCY',
                'definition' => 'Authorized emergency preparedness spending reported through an approved evidence path.', 'numerator' => 'Authorized preparedness spending evidence.', 'denominator' => 'Not applicable.',
                'period' => 'annual', 'source_path' => 'Authorized preparedness evidence path', 'calculation_method' => 'Use only an authorized preparedness evidence path; no proxy is admitted.',
                'quality_rules' => ['requires_authorized_evidence_path' => true], 'limitations' => ['statement' => 'No proxy will be admitted without an authorized evidence path.'],
                'dependency_requirements' => [['type' => 'authorized_evidence_path', 'label' => 'an authorized preparedness evidence path']],
            ],
        ];
    }
}
