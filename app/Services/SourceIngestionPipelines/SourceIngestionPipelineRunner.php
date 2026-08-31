<?php

namespace App\Services\SourceIngestionPipelines;

use App\Models\SourceIngestionPipeline;
use Illuminate\Support\Facades\Pipeline;

class SourceIngestionPipelineRunner
{
    public function __construct(private readonly SourceIngestionAdapterRegistry $registry) {}

    public function run(SourceIngestionPipeline $pipeline, IngestionPipelineContext $context): IngestionPipelineContext
    {
        $pipeline->loadMissing('steps');
        $steps = $pipeline->steps;
        $this->registry->validateExecutableSequence($steps, $context->payload !== '');
        $pipes = $steps->map(fn ($step): object => $this->registry->resolve($step))->all();

        $context->manifest['pipeline_id'] = $pipeline->pipeline_id;
        $context->manifest['pipeline_version'] = $pipeline->version;

        /** @var IngestionPipelineContext $result */
        $result = Pipeline::send($context)
            ->through($pipes)
            ->thenReturn();

        return $result;
    }
}
