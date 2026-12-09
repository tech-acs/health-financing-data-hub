<?php

namespace App\Services\SourceIngestionPipelines\Pipes;

use App\Services\GeographyScopeResolver;
use App\Services\SourceIngestionPipelines\IngestionPipelineContext;
use App\Services\SourcePayloadParser;
use Closure;
use Throwable;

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
        if ($context->warehousePreview !== null) {
            $format = strtoupper((string) ($context->metadata['format'] ?? ''));
            if ($format === 'PDF') {
                $context->manifest['parser_version'] = config('health_financing.ingestion.parser_version');

                return $next($context);
            }
            $allowedFormats = $this->configuration['allowed_formats'] ?? ['CSV', 'JSON', 'XLSX'];
            if (! in_array($format, ['CSV', 'JSON', 'XLSX'], true) || ! is_array($allowedFormats) || ! in_array($format, $allowedFormats, true)) {
                $context->manifest['structural_findings'] = ['Unsupported format. Configure a CSV, JSON or XLSX source.'];
            } else {
                try {
                    [$context->records, $context->manifest['structural_findings']] = ($context->warehousePreview)($context->payload, $format, $this->configuration);
                } catch (Throwable) {
                    $context->manifest['structural_findings'] = ['The source could not be read as '.$format.'. Check the file and parsing configuration.'];
                }
            }
            $context->manifest['parser_version'] = config('health_financing.ingestion.parser_version');

            return $next($context);
        }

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
