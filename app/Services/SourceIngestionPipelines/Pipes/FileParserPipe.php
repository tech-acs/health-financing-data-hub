<?php

namespace App\Services\SourceIngestionPipelines\Pipes;

use App\Services\GeographyScopeResolver;
use App\Services\SourceIngestionPipelines\IngestionPipelineContext;
use App\Services\SourcePayloadParser;
use Closure;

class FileParserPipe
{
    /** @param array<string, mixed> $configuration */
    public function __construct(
        private readonly SourcePayloadParser $payloadParser,
        private readonly GeographyScopeResolver $geographyResolver,
        private readonly array $configuration,
    ) {}

    public function handle(IngestionPipelineContext $context, Closure $next): IngestionPipelineContext
    {
        $context->records = $this->payloadParser->parse(
            $context->payload,
            (string) ($context->metadata['format'] ?? ''),
            $context->metadata,
            $this->configuration,
        );
        foreach ($context->records as $record) {
            $this->geographyResolver->assertCovered((string) ($context->metadata['geography'] ?? ''), $record['geography']);
        }
        $context->manifest['parser_version'] = config('health_financing.ingestion.parser_version');

        return $next($context);
    }
}
