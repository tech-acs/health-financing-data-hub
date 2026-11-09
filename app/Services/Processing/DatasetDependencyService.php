<?php

namespace App\Services\Processing;

use App\Models\DatasetDependency;

class DatasetDependencyService
{
    public function record(string $countryCode, string $inputKind, int $inputId, string $outputKind, int $outputId): void
    {
        DatasetDependency::query()->insertOrIgnore([
            'country_code' => $countryCode, 'input_kind' => $inputKind, 'input_id' => $inputId,
            'output_kind' => $outputKind, 'output_id' => $outputId,
        ]);
    }

    /** @return array<int, array{kind: string, id: int}> */
    public function ancestors(string $countryCode, string $kind, int $id, ?int $limit = null): array
    {
        return $this->traverse($countryCode, $kind, $id, 'output', 'input', $limit);
    }

    /** @return array<int, array{kind: string, id: int}> */
    public function dependents(string $countryCode, string $kind, int $id, ?int $limit = null): array
    {
        return $this->traverse($countryCode, $kind, $id, 'input', 'output', $limit);
    }

    /** @return array<int, array{kind: string, id: int}> */
    private function traverse(string $countryCode, string $kind, int $id, string $from, string $to, ?int $limit): array
    {
        $pending = [['kind' => $kind, 'id' => $id]];
        $visited = [];
        $related = [];
        while ($pending !== []) {
            $frontier = collect($pending)->reject(function (array $node) use (&$visited): bool {
                $key = $node['kind'].':'.$node['id'];
                if (isset($visited[$key])) {
                    return true;
                }
                $visited[$key] = true;

                return false;
            })->groupBy('kind');
            $pending = [];
            foreach ($frontier as $nodeKind => $nodes) {
                foreach ($nodes->pluck('id')->chunk(500) as $ids) {
                    foreach (DatasetDependency::query()->where('country_code', $countryCode)
                        ->where($from.'_kind', $nodeKind)->whereIn($from.'_id', $ids)->lazyById(200) as $edge) {
                        $next = ['kind' => $edge->{$to.'_kind'}, 'id' => (int) $edge->{$to.'_id'}];
                        $related[] = $next;
                        $pending[] = $next;
                        if ($limit !== null && count($related) >= $limit) {
                            return $related;
                        }
                    }
                }
            }
        }

        return $related;
    }
}
