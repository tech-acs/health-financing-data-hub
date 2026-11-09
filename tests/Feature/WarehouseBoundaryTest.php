<?php

use App\Services\SourceIngestionPipelines\IngestionPipelineContext;
use App\Services\SourceIngestionPipelines\LegacySemanticProcessingBridge;
use App\Services\SourceIngestionPipelines\SourceIngestionAdapterRegistry;
use App\Services\SourceIngestionPipelines\SourceIngestionPipelineRunner;
use App\Services\Warehouse\StageSourceSubmissionService;

arch('collection execution and staging are owned by Warehouse operations')
    ->expect([SourceIngestionPipelineRunner::class, StageSourceSubmissionService::class])
    ->toOnlyBeUsedIn('App\Services\Warehouse');

arch('consumers cannot supply parsed records through a collection context')
    ->expect(IngestionPipelineContext::class)
    ->toOnlyBeUsedIn(['App\Services\Warehouse', 'App\Services\SourceIngestionPipelines']);

arch('automatic semantic processing is confined to the temporary intake bridge')
    ->expect(LegacySemanticProcessingBridge::class)
    ->toOnlyBeUsedIn(SourceIngestionPipelineRunner::class);

arch('adapter execution details stay behind the Warehouse configuration operation')
    ->expect(SourceIngestionAdapterRegistry::class)
    ->toOnlyBeUsedIn(['App\Services\Warehouse', 'App\Services\SourceIngestionPipelines']);
