<?php

namespace App\Services\SourceIngestionPipelines;

use App\Enums\GeographyLevel;
use App\Enums\SourceIngestionAdapterKey;
use App\Enums\SourceIngestionAdapterStage;
use App\Enums\SourceIngestionArtifactType;
use App\Models\SourceIngestionPipelineStep;
use App\Services\GeographyScopeResolver;
use App\Services\SourceIngestionPipelines\Pipes\ApiPullPipe;
use App\Services\SourceIngestionPipelines\Pipes\FileParserPipe;
use App\Services\SourceIngestionPipelines\Pipes\FileUploadPipe;
use App\Services\SourceIngestionPipelines\Pipes\SftpPickupPipe;
use App\Services\SourcePayloadParser;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class SourceIngestionAdapterRegistry
{
    public function __construct(
        private readonly SourcePayloadParser $payloadParser,
        private readonly GeographyScopeResolver $geographyResolver,
        private readonly SourceIngestionPipelineSequenceValidator $sequenceValidator,
    ) {}

    /**
     * @return array<string, array{label: string, description: string, version: string, executable: bool, stage: string, accepts: string, produces: string, configuration: array<int, array<string, mixed>>}>
     */
    public function descriptors(): array
    {
        return [
            SourceIngestionAdapterKey::FileUpload->value => [
                'label' => 'File upload',
                'description' => 'Accepts a file supplied by the collector for this source.',
                'version' => '1.0.0',
                'executable' => true,
                'stage' => SourceIngestionAdapterStage::Acquisition->value,
                'accepts' => SourceIngestionArtifactType::UploadedFile->value,
                'produces' => SourceIngestionArtifactType::PreservedPayload->value,
                'configuration' => [],
            ],
            SourceIngestionAdapterKey::FileParser->value => [
                'label' => 'File parser',
                'description' => 'Decodes preserved CSV, JSON, or XLSX payloads into normalized source records using configurable sheets, header rows, record paths, and field mappings.',
                'version' => '1.0.0',
                'executable' => true,
                'stage' => SourceIngestionAdapterStage::Decoding->value,
                'accepts' => SourceIngestionArtifactType::PreservedPayload->value,
                'produces' => SourceIngestionArtifactType::SourceRecords->value,
                'configuration' => [
                    ['key' => 'allowed_formats', 'type' => 'multiselect', 'label' => 'Allowed formats', 'required' => true, 'default' => ['CSV', 'JSON', 'XLSX'], 'options' => ['CSV' => 'CSV', 'JSON' => 'JSON', 'XLSX' => 'XLSX']],
                    ['key' => 'sheet_name', 'type' => 'string', 'label' => 'Sheet name', 'required' => false, 'hint' => 'Optional XLSX sheet name.'],
                    ['key' => 'header_row', 'type' => 'number', 'label' => 'Header row', 'required' => false, 'default' => 1, 'hint' => 'One-based row number used for column headers.'],
                    ['key' => 'records_path', 'type' => 'string', 'label' => 'JSON records path', 'required' => false, 'hint' => 'Optional dot path to the record list, for example data.results.'],
                    ['key' => 'field_mapping', 'type' => 'json', 'label' => 'Field mapping', 'required' => false, 'default' => [], 'hint' => 'Map normalized fields to source fields. Example: {"concept":"indicator_code","source_label":"label","value":"amount"}.'],
                ],
            ],
            SourceIngestionAdapterKey::ApiPull->value => [
                'label' => 'API pull',
                'description' => 'Fetches a payload from a deployment-managed HTTP connection and preserves its original bytes and response metadata without parsing.',
                'version' => '1.0.0',
                'executable' => true,
                'stage' => SourceIngestionAdapterStage::Acquisition->value,
                'accepts' => SourceIngestionArtifactType::ExternalSource->value,
                'produces' => SourceIngestionArtifactType::PreservedPayload->value,
                'configuration' => [
                    ['key' => 'connection', 'type' => 'string', 'label' => 'API connection', 'required' => true, 'hint' => 'Use a named connection configured by the deployment administrator.'],
                    ['key' => 'path', 'type' => 'string', 'label' => 'Request path', 'required' => true, 'hint' => 'Use a relative path such as /api/dataValueSets.'],
                    ['key' => 'query', 'type' => 'json', 'label' => 'Query parameters', 'required' => false, 'default' => [], 'hint' => 'Optional JSON object of query parameters.'],
                    ['key' => 'format', 'type' => 'select', 'label' => 'Response format', 'required' => true, 'default' => 'JSON', 'options' => ['JSON' => 'JSON', 'CSV' => 'CSV', 'BINARY' => 'Other / binary']],
                ],
            ],
            SourceIngestionAdapterKey::SftpPickup->value => [
                'label' => 'SFTP / file pickup',
                'description' => 'Retrieves an original file from a deployment-managed SFTP disk, preserving its remote path, byte size, and checksum without parsing.',
                'version' => '1.0.0',
                'executable' => true,
                'stage' => SourceIngestionAdapterStage::Acquisition->value,
                'accepts' => SourceIngestionArtifactType::ExternalSource->value,
                'produces' => SourceIngestionArtifactType::PreservedPayload->value,
                'configuration' => [
                    ['key' => 'disk', 'type' => 'string', 'label' => 'Filesystem disk', 'required' => true, 'hint' => 'Use a named SFTP disk configured by the deployment administrator.'],
                    ['key' => 'remote_path', 'type' => 'string', 'label' => 'Remote file path', 'required' => true, 'hint' => 'Use a path relative to the configured disk root.'],
                    ['key' => 'format', 'type' => 'select', 'label' => 'File format', 'required' => true, 'default' => 'XLSX', 'options' => ['CSV' => 'CSV', 'JSON' => 'JSON', 'XLSX' => 'XLSX', 'BINARY' => 'Other / binary']],
                ],
            ],
            SourceIngestionAdapterKey::Aggregation->value => [
                'label' => 'Aggregation',
                'description' => 'Rolls normalized source records up to a selected geography level while retaining each contributing value and payload locator in transformation lineage.',
                'version' => '1.0.0',
                'executable' => true,
                'stage' => SourceIngestionAdapterStage::Transformation->value,
                'accepts' => SourceIngestionArtifactType::SourceRecords->value,
                'produces' => SourceIngestionArtifactType::SourceRecords->value,
                'configuration' => [[
                    'key' => 'target_level',
                    'type' => 'select',
                    'label' => 'Target geography level',
                    'required' => true,
                    'default' => GeographyLevel::National->value,
                    'options' => collect(GeographyLevel::cases())->mapWithKeys(fn (GeographyLevel $level): array => [$level->value => str($level->value)->headline()])->all(),
                    'hint' => 'Roll records up to this geography level.',
                ]],
            ],
        ];
    }

    /**
     * @param  iterable<SourceIngestionPipelineStep|array<string, mixed>>  $steps
     */
    public function validateSequence(iterable $steps): void
    {
        $this->sequenceValidator->validate($steps, $this->descriptors());
    }

    /** @param iterable<SourceIngestionPipelineStep|array<string, mixed>> $steps */
    public function validateExecutableSequence(iterable $steps, bool $payloadSupplied = true): void
    {
        $this->sequenceValidator->validate($steps, $this->descriptors(), $payloadSupplied);
    }

    public function resolve(SourceIngestionPipelineStep $step): object
    {
        return match ($step->adapter_key) {
            SourceIngestionAdapterKey::FileUpload->value => new FileUploadPipe,
            SourceIngestionAdapterKey::FileParser->value => new FileParserPipe($this->payloadParser, $this->geographyResolver, $step->configuration ?? []),
            SourceIngestionAdapterKey::ApiPull->value => new ApiPullPipe($step->configuration ?? []),
            SourceIngestionAdapterKey::SftpPickup->value => new SftpPickupPipe($step->configuration ?? []),
            default => throw new InvalidArgumentException("The ingestion adapter [{$step->adapter_key}] is not executable."),
        };
    }

    public function isExecutable(string $adapterKey): bool
    {
        return (bool) ($this->descriptors()[$adapterKey]['executable'] ?? false);
    }

    /** @return array<int, array<string, mixed>> */
    public function configurationSchema(string $adapterKey): array
    {
        return $this->descriptors()[$adapterKey]['configuration'] ?? [];
    }

    /** @return array<string, mixed> */
    public function defaultConfiguration(string $adapterKey): array
    {
        return collect($this->configurationSchema($adapterKey))
            ->filter(fn (array $field): bool => array_key_exists('default', $field))
            ->mapWithKeys(fn (array $field): array => [$field['key'] => $field['default']])
            ->all();
    }

    /** @param array<string, mixed> $configuration @return array<string, mixed> */
    public function validateConfiguration(string $adapterKey, array $configuration): array
    {
        $schema = $this->configurationSchema($adapterKey);
        $allowedKeys = collect($schema)->pluck('key')->all();
        $unknownKeys = array_diff(array_keys($configuration), $allowedKeys);
        if ($unknownKeys !== []) {
            throw new InvalidArgumentException('Unknown configuration key(s) for adapter ['.$adapterKey.']: '.implode(', ', $unknownKeys));
        }

        $rules = [];
        foreach ($schema as $field) {
            $rules[$field['key']] = [($field['required'] ?? false) ? 'required' : 'nullable', match ($field['type']) {
                'boolean' => 'boolean',
                'number' => 'numeric',
                'select' => 'string',
                'multiselect', 'json' => 'array',
                default => 'string',
            }];
            if (isset($field['options'])) {
                if ($field['type'] === 'multiselect') {
                    $rules[$field['key'].'.*'] = [Rule::in(array_keys($field['options']))];
                } else {
                    $rules[$field['key']][] = Rule::in(array_keys($field['options']));
                }
            }
        }

        return Validator::make([...$this->defaultConfiguration($adapterKey), ...$configuration], $rules)->validate();
    }
}
