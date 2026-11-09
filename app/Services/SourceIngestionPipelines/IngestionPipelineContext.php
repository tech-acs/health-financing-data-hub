<?php

namespace App\Services\SourceIngestionPipelines;

use App\Models\SourceSubmission;
use App\Models\User;
use Closure;

final class IngestionPipelineContext
{
    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<int, array<string, mixed>>  $records
     * @param  array<string, mixed>  $manifest
     * @param  ?Closure(string, string, array<string, mixed>): array{array<int, array<string, mixed>>, array<int, string>}  $warehousePreview
     */
    public function __construct(
        public readonly User $actor,
        public string $payload,
        public array $metadata,
        public array $records = [],
        public array $manifest = [],
        public ?SourceSubmission $submission = null,
        public ?Closure $warehousePreview = null,
    ) {}
}
