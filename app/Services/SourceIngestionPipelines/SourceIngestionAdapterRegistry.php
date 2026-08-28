<?php

namespace App\Services\SourceIngestionPipelines;

use App\Enums\SourceIngestionAdapterKey;
use App\Models\SourceIngestionPipelineStep;
use App\Services\SourceIngestionPipelines\Pipes\FileParserPipe;
use App\Services\SourcePayloadParser;
use InvalidArgumentException;

class SourceIngestionAdapterRegistry
{
    public function __construct(private readonly SourcePayloadParser $payloadParser) {}

    /**
     * @return array<string, array{label: string, description: string, version: string, executable: bool}>
     */
    public function descriptors(): array
    {
        return [
            SourceIngestionAdapterKey::FileParser->value => [
                'label' => 'File parser',
                'description' => 'Parse governed CSV and JSON source payloads into normalized source rows.',
                'version' => '1.0.0',
                'executable' => true,
            ],
            SourceIngestionAdapterKey::Aggregation->value => [
                'label' => 'Aggregation',
                'description' => 'Roll records up to a declared geography resolution. Available in a future pipeline version.',
                'version' => 'reserved',
                'executable' => false,
            ],
            SourceIngestionAdapterKey::OpenHimGateway->value => [
                'label' => 'OpenHIM gateway',
                'description' => 'Receive or route data through the national interoperability gateway.',
                'version' => 'reserved',
                'executable' => false,
            ],
            SourceIngestionAdapterKey::ApiPull->value => [
                'label' => 'API pull',
                'description' => 'Retrieve a source result from a configured API connector.',
                'version' => 'reserved',
                'executable' => false,
            ],
            SourceIngestionAdapterKey::EventInput->value => [
                'label' => 'Event input',
                'description' => 'Accept source events from a configured event channel.',
                'version' => 'reserved',
                'executable' => false,
            ],
        ];
    }

    public function resolve(SourceIngestionPipelineStep $step): object
    {
        return match ($step->adapter_key) {
            SourceIngestionAdapterKey::FileParser->value => new FileParserPipe($this->payloadParser),
            default => throw new InvalidArgumentException("The ingestion adapter [{$step->adapter_key}] is not executable."),
        };
    }

    public function isExecutable(string $adapterKey): bool
    {
        return (bool) ($this->descriptors()[$adapterKey]['executable'] ?? false);
    }
}
