<?php

namespace App\Services\SourceIngestionPipelines;

use App\Enums\SourceIngestionAdapterStage;
use App\Models\SourceIngestionPipeline;
use Illuminate\Support\Facades\Pipeline;

/**
 * Temporary preservation of the existing intake contract for #26.
 * Remove automatic semantic execution in #28 (backlog ticket 3); move
 * configured transformations into explicit processing in #29 (ticket 4).
 * Acquisition and decoding must remain in the collection runner.
 */
final class LegacySemanticProcessingBridge
{
    public function __construct(private readonly SourceIngestionAdapterRegistry $registry) {}

    public function process(SourceIngestionPipeline $pipeline, IngestionPipelineContext $context): IngestionPipelineContext
    {
        $descriptors = $this->registry->descriptors();
        $pipes = $pipeline->steps
            ->filter(fn ($step): bool => $descriptors[$step->adapter_key]['stage'] === SourceIngestionAdapterStage::Transformation->value)
            ->map(fn ($step): object => $this->registry->resolve($step))->all();

        /** @var IngestionPipelineContext $result */
        $result = Pipeline::send($context)->through($pipes)->thenReturn();

        return $result;
    }
}
