<?php

namespace App\Services\SourceIngestionPipelines;

use App\Enums\SourceIngestionAdapterStage;
use App\Models\SourceIngestionPipeline;
use Illuminate\Support\Facades\Pipeline;

class SourceIngestionPipelineRunner
{
    public function __construct(
        private readonly SourceIngestionAdapterRegistry $registry,
    ) {}

    public function run(SourceIngestionPipeline $pipeline, IngestionPipelineContext $context): IngestionPipelineContext
    {
        return $this->collect($pipeline, $context);
    }

    public function preserve(SourceIngestionPipeline $pipeline, IngestionPipelineContext $context): IngestionPipelineContext
    {
        $pipeline->loadMissing('steps');
        $steps = $pipeline->steps->whereIn('adapter_key', ['file_upload', 'api_pull', 'sftp_pickup']);
        $context->manifest['pipeline_id'] = $pipeline->pipeline_id;
        $context->manifest['pipeline_version'] = $pipeline->version;
        $context->manifest['byte_size'] = strlen($context->payload);
        if ($steps->isEmpty() && ($context->metadata['uploaded'] ?? false)) {
            return $context;
        }
        $this->registry->validateExecutableSequence($steps, $context->metadata['uploaded'] ?? false);

        $result = Pipeline::send($context)->through($steps->map(fn ($step): object => $this->registry->resolve($step))->all())->thenReturn();
        $result->manifest['byte_size'] = strlen($result->payload);

        return $result;
    }

    public function collect(SourceIngestionPipeline $pipeline, IngestionPipelineContext $context): IngestionPipelineContext
    {
        $pipeline->loadMissing('steps');
        $steps = $pipeline->steps;
        $this->registry->validateExecutableSequence($steps, $context->payload !== '');
        $descriptors = $this->registry->descriptors();
        $pipes = $steps
            ->reject(fn ($step): bool => $descriptors[$step->adapter_key]['stage'] === SourceIngestionAdapterStage::Transformation->value)
            ->map(fn ($step): object => $this->registry->resolve($step))->all();

        $context->manifest['pipeline_id'] = $pipeline->pipeline_id;
        $context->manifest['pipeline_version'] = $pipeline->version;

        /** @var IngestionPipelineContext $result */
        $result = Pipeline::send($context)
            ->through($pipes)
            ->thenReturn();

        return $result;
    }
}
