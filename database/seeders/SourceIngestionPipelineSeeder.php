<?php

namespace Database\Seeders;

use App\Enums\SourceIngestionPipelineStatus;
use App\Models\DataSource;
use App\Models\SourceIngestionPipeline;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Validation\ValidationException;

class SourceIngestionPipelineSeeder extends Seeder
{
    public function run(?User $administrator = null): void
    {
        if (config('health_financing.instance.country_code') !== 'ETH') {
            return;
        }

        $administrator ??= User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', 'instance-administrator'))
            ->first();

        if ($administrator === null) {
            throw ValidationException::withMessages(['pipeline' => 'An instance administrator is required before source pipelines can be seeded.']);
        }

        foreach ($this->pipelineDefinitions() as $definition) {
            $dataSource = DataSource::query()
                ->where('country_code', 'ETH')
                ->where('code', $definition['source_code'])
                ->first();

            if ($dataSource === null || $dataSource->ingestionPipelines()->exists()) {
                continue;
            }

            $pipeline = SourceIngestionPipeline::create([
                'pipeline_id' => (string) str()->uuid(),
                'data_source_id' => $dataSource->id,
                'country_code' => $dataSource->country_code,
                'name' => $definition['name'],
                'description' => $definition['description'],
                'version' => '1.0.0',
                'status' => SourceIngestionPipelineStatus::Active,
                'created_by_user_id' => $administrator->id,
                'activated_by_user_id' => $administrator->id,
                'activated_at' => now(),
            ]);

            $pipeline->steps()->create([
                'position' => 1,
                'adapter_key' => 'file_parser',
                'adapter_version' => '1.0.0',
                'configuration' => $definition['configuration'],
            ]);
        }
    }

    /** @return array<int, array{source_code: string, name: string, description: string, configuration: array<string, mixed>}> */
    private function pipelineDefinitions(): array
    {
        return [
            [
                'source_code' => 'IFMIS',
                'name' => 'IFMIS file ingestion pipeline',
                'description' => 'Parses governed IFMIS CSV, JSON, or XLSX exports before staging.',
                'configuration' => ['allowed_formats' => ['CSV', 'JSON', 'XLSX']],
            ],
            [
                'source_code' => 'IBEX',
                'name' => 'IBEX file ingestion pipeline',
                'description' => 'Parses governed IBEX CSV, JSON, or XLSX exports before staging.',
                'configuration' => ['allowed_formats' => ['CSV', 'JSON', 'XLSX']],
            ],
            [
                'source_code' => 'DHIS2',
                'name' => 'DHIS2 aggregate response pipeline',
                'description' => 'Parses preserved DHIS2 aggregate responses with stable source identifiers and geography fields.',
                'configuration' => [
                    'allowed_formats' => ['CSV', 'JSON'],
                    'records_path' => 'dataValues',
                    'field_mapping' => [
                        'concept' => 'dataElement',
                        'source_label' => 'dataElement',
                        'value' => 'value',
                        'period' => 'period',
                        'geography' => 'orgUnit',
                    ],
                ],
            ],
            [
                'source_code' => 'ESS',
                'name' => 'ESS file ingestion pipeline',
                'description' => 'Parses governed Ethiopian Statistical Service CSV, JSON, or XLSX source material.',
                'configuration' => ['allowed_formats' => ['CSV', 'JSON', 'XLSX']],
            ],
            [
                'source_code' => 'ETH_NHA',
                'name' => 'Ethiopia National Health Accounts file ingestion pipeline',
                'description' => 'Parses governed Ethiopia National Health Accounts CSV, JSON, or XLSX evidence.',
                'configuration' => ['allowed_formats' => ['CSV', 'JSON', 'XLSX']],
            ],
        ];
    }
}
