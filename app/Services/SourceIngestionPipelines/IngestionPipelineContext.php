<?php

namespace App\Services\SourceIngestionPipelines;

use App\Models\SourceSubmission;
use App\Models\User;

final class IngestionPipelineContext
{
    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<int, array<string, mixed>>  $records
     * @param  array<string, mixed>  $manifest
     */
    public function __construct(
        public readonly User $actor,
        public readonly string $payload,
        public readonly array $metadata,
        public array $records = [],
        public array $manifest = [],
        public ?SourceSubmission $submission = null,
    ) {}
}
