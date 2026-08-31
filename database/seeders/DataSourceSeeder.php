<?php

namespace Database\Seeders;

use App\Models\DataSource;
use App\Models\SourceOwner;
use App\Models\SourceOwnerType;
use Illuminate\Database\Seeder;

class DataSourceSeeder extends Seeder
{
    public function run(): void
    {
        if (config('health_financing.instance.country_code') !== 'ETH') {
            return;
        }

        $providers = [
            ['name' => 'Ministry of Finance', 'type' => 'Government ministry'],
            ['name' => 'Ministry of Health', 'type' => 'Government ministry'],
            ['name' => 'Ethiopian Statistical Service', 'type' => 'Government agency'],
        ];

        foreach ($providers as $provider) {
            $owner = SourceOwner::query()->firstOrCreate(
                ['country_code' => config('health_financing.instance.country_code'), 'name' => $provider['name']],
                ['source_owner_type_id' => SourceOwnerType::query()->where('name', $provider['type'])->value('id')],
            );

            foreach ($this->sourcesFor($provider['name']) as $source) {
                $dataSource = DataSource::query()->firstOrNew(
                    ['country_code' => $owner->country_code, 'source_owner_id' => $owner->id, 'code' => $source['code']],
                );
                $dataSource->fill([...$source, 'status' => 'ACTIVE']);
                $dataSource->data_source_id ??= (string) str()->uuid();
                $dataSource->save();
            }
        }
    }

    /** @return array<int, array{code: string, name: string, description: string, contact: string, provenance_uri: string}> */
    private function sourcesFor(string $provider): array
    {
        return match ($provider) {
            'Ministry of Finance' => [
                [
                    'code' => 'IFMIS',
                    'name' => 'Integrated Financial Management Information System',
                    'description' => 'Ethiopia Treasury and public-sector financial management source system.',
                    'contact' => 'Ministry of Finance',
                    'provenance_uri' => 'https://www.mofed.gov.et/programmes-projects/ifmis/',
                ],
                [
                    'code' => 'IBEX',
                    'name' => 'Integrated Budget and Expenditure System',
                    'description' => 'Ethiopia public financial management and budget execution source system.',
                    'contact' => 'Ministry of Finance',
                    'provenance_uri' => 'https://www.pefa.org/node/161',
                ],
            ],
            'Ministry of Health' => [
                [
                    'code' => 'DHIS2',
                    'name' => 'District Health Information Software 2',
                    'description' => 'Ethiopia national routine health information and aggregate reporting system.',
                    'contact' => 'Ministry of Health',
                    'provenance_uri' => 'https://dhis2.org/enhancing-healthcare-in-ethiopia-using-dhis2/',
                ],
                [
                    'code' => 'ETH_NHA',
                    'name' => 'Ethiopia National Health Accounts',
                    'description' => 'Ethiopia National Health Accounts publications and source evidence.',
                    'contact' => 'Ministry of Health',
                    'provenance_uri' => 'https://apps.who.int/nha/database/DocumentationCentre/GetFile/60033121/en',
                ],
            ],
            'Ethiopian Statistical Service' => [
                [
                    'code' => 'ESS',
                    'name' => 'Ethiopian Statistical Service datasets',
                    'description' => 'Official Ethiopian statistics, national accounts, survey, and denominator source material.',
                    'contact' => 'Ethiopian Statistical Service',
                    'provenance_uri' => 'https://ghdx.healthdata.org/organizations/central-statistics-agency-ethiopia',
                ],
            ],
            default => [],
        };
    }
}
