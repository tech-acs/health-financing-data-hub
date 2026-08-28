<?php

namespace Database\Seeders;

use App\Models\DomainConcept;
use Illuminate\Database\Seeder;

class DomainConceptSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->concepts() as $concept) {
            DomainConcept::query()->firstOrCreate(
                ['country_code' => config('health_financing.instance.country_code'), 'code' => $concept['code']],
                ['domain' => $concept['domain'], 'name' => $concept['name'], 'description' => null, 'is_active' => true],
            );
        }
    }

    /** @return array<int, array{domain: string, code: string, name: string}> */
    private function concepts(): array
    {
        $groups = [
            'health_expenditure' => ['Total health expenditure', 'Current health expenditure', 'Capital health expenditure', 'Domestic health expenditure', 'External health expenditure', 'Public health expenditure', 'Private health expenditure', 'Government health expenditure', 'Household health expenditure', 'Donor expenditure', 'Out-of-pocket expenditure', 'Prepaid health expenditure', 'Insurance expenditure', 'Health-financing transfers', 'Health-sector investment'],
            'financing_system' => ['Health-financing system', 'Health-financing policy', 'Health-financing strategy', 'Domestic resource mobilization', 'Risk pooling', 'Strategic purchasing', 'Provider payment', 'Benefit package', 'Entitlement', 'Insurance coverage', 'Social health insurance', 'Community-based health insurance', 'Private health insurance', 'Donor financing', 'Innovative financing', 'External assistance'],
            'public_finance' => ['Government revenue', 'Tax revenue', 'Non-tax revenue', 'Health budget', 'Budget ceiling', 'Budget allocation', 'Budget release', 'Budget execution', 'Actual expenditure', 'Commitment', 'Procurement', 'Arrears', 'Debt service', 'Public debt', 'Medium-term expenditure framework', 'Fiscal space'],
            'health_system' => ['Health service', 'Service coverage', 'Health-care access', 'Health-care utilization', 'Health workforce', 'Medicines', 'Medical supplies', 'Health infrastructure', 'Quality of care', 'Disease burden', 'Health outcomes', 'Universal health coverage', 'Financial protection', 'Health security', 'Emergency preparedness', 'Health-system resilience'],
            'economic_and_population_context' => ['Gross domestic product', 'Inflation', 'Exchange rate', 'Population', 'Demographic structure', 'Poverty', 'Household income', 'Economic growth', 'Human capital', 'Economic resilience'],
        ];

        return collect($groups)->flatMap(fn (array $names, string $domain): array => collect($names)->map(fn (string $name): array => ['domain' => $domain, 'code' => str($name)->snake()->toString(), 'name' => $name])->all())->all();
    }
}
