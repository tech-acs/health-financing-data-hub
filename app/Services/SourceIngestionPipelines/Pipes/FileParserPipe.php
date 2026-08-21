<?php

namespace App\Services\SourceIngestionPipelines\Pipes;

use App\Services\SourceIngestionPipelines\IngestionPipelineContext;
use App\Services\SourcePayloadParser;
use Closure;

class FileParserPipe
{
    public function __construct(private readonly SourcePayloadParser $payloadParser) {}

    public function handle(IngestionPipelineContext $context, Closure $next): IngestionPipelineContext
    {
        $context->records = $this->payloadParser->parse(
            $context->payload,
            (string) ($context->metadata['format'] ?? ''),
            $context->metadata,
        );
        $context->manifest['parser_version'] = config('health_financing.ingestion.parser_version');

        return $next($context);
    }
}
