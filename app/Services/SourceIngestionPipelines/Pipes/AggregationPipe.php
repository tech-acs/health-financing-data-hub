<?php

namespace App\Services\SourceIngestionPipelines\Pipes;

use App\Enums\GeographyLevel;
use App\Services\GeographyScopeResolver;
use App\Services\SourceIngestionPipelines\IngestionPipelineContext;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Validation\ValidationException;

final class AggregationPipe
{
    /** @param array<string, mixed> $configuration */
    public function __construct(private readonly GeographyScopeResolver $geographyResolver, private readonly array $configuration) {}

    public function handle(IngestionPipelineContext $context, Closure $next): IngestionPipelineContext
    {
        $targetLevel = GeographyLevel::tryFrom((string) ($this->configuration['target_level'] ?? ''));
        if ($targetLevel === null) {
            throw ValidationException::withMessages(['pipeline' => 'Aggregation requires a valid target_level.']);
        }
        $groups = [];
        foreach ($context->records as $record) {
            $geography = $this->geographyResolver->ancestorAtLevel($record['geography'], $targetLevel);
            $key = implode('|', [$record['concept'], $record['source_code'] ?? '', $record['source_label'], $record['unit'], $record['period'], $geography->code]);
            if (! isset($groups[$key])) {
                $groups[$key] = [...$record, 'geography' => $geography->code, 'value' => '0', 'payload_locator' => 'aggregate:'.sha1($key), 'raw_payload' => ['aggregation' => true, 'target_level' => $targetLevel->value], 'transformation_lineage' => []];
            }
            $groups[$key]['value'] = BigDecimal::of((string) $groups[$key]['value'])->plus((string) $record['value'])->toScale(8)->toString();
            $groups[$key]['transformation_lineage'][] = ['payload_locator' => $record['payload_locator'], 'geography' => $record['geography'], 'value' => (string) $record['value']];
        }
        $context->records = collect($groups)->sortKeys()->values()->all();
        $context->manifest['aggregation'] = ['version' => '1.0.0', 'target_level' => $targetLevel->value, 'input_count' => collect($context->records)->sum(fn (array $record): int => count($record['transformation_lineage'])), 'output_count' => count($context->records)];

        return $next($context);
    }
}
