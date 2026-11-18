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

    public function acquireOriginal(SourceIngestionPipeline $pipeline, IngestionPipelineContext $context): IngestionPipelineContext
    {
        $pipeline->loadMissing('steps');
        $this->registry->validateExecutableSequence($pipeline->steps, $context->payload !== '');
        $descriptors = $this->registry->descriptors();
        $pipes = $pipeline->steps
            ->filter(fn ($step): bool => $descriptors[$step->adapter_key]['stage'] === SourceIngestionAdapterStage::Acquisition->value)
            ->map(fn ($step): object => $this->registry->resolve($step))->all();

        $context->manifest['pipeline_id'] = $pipeline->pipeline_id;
        $context->manifest['pipeline_version'] = $pipeline->version;

        return Pipeline::send($context)->through($pipes)->thenReturn();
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
