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
        $providers = [
            ['name' => 'Ministry of Finance', 'type' => 'government_ministry'],
            ['name' => 'Ministry of Health', 'type' => 'government_ministry'],
        ];

        foreach ($providers as $provider) {
            $owner = SourceOwner::query()->firstOrCreate(
                ['country_code' => config('health_financing.instance.country_code'), 'name' => $provider['name']],
                ['source_owner_type_id' => SourceOwnerType::query()->where('code', $provider['type'])->value('id')],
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

    /** @return array<int, array{code: string, name: string, type: string}> */
    private function sourcesFor(string $provider): array
    {
        return match ($provider) {
            'Ministry of Finance' => [
                ['code' => 'IFMIS', 'name' => 'Integrated Financial Management Information System', 'type' => 'operational_system'],
            ],
            'Ministry of Health' => [
                ['code' => 'DHIS2', 'name' => 'District Health Information Software 2', 'type' => 'operational_system'],
            ],
            default => [],
        };
    }
}
