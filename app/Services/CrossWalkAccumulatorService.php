<?php

namespace App\Services;

use App\Enums\SourceMappingRuleStatus;
use App\Models\SourceMappingRule;
use App\Models\SourceRow;
use App\Models\StagedSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class CrossWalkAccumulatorService
{
    /**
     * @return Collection<int, StagedSource>
     */
    public function datasets(): Collection
    {
        return StagedSource::query()
            ->with(['submission', 'dataSource.provider'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->whereHas('rows')
            ->latest('staged_at')
            ->limit(100)
            ->get();
    }

    /**
     * @return array{source: StagedSource, items: Collection<int, array<string, mixed>>, configured: int, total: int}
     */
    public function snapshot(StagedSource $source): array
    {
        $source->loadMissing(['submission', 'dataSource.provider', 'rows']);
        $items = collect($this->queueItems($source));
        $configured = $items->filter(fn (array $item): bool => $item['state'] === 'configured')->count();

        return [
            'source' => $source,
            'items' => $items,
            'configured' => $configured,
            'total' => $items->count(),
        ];
    }

    /**
     * @return array{source_label: string, source_code: ?string, row_count: int, value: float, period: string, unit: string, concept: string, rules: Collection<int, SourceMappingRule>, excluded_rules: Collection<int, SourceMappingRule>, validation_messages: Collection<int, string>, allocated: float, remaining: float, state: string, approval_state: string}
     */
    public function item(StagedSource $source, int $index): array
    {
        $items = collect($this->queueItems($source));

        return $items->get($index) ?? $items->first() ?? [
            'source_label' => '',
            'source_code' => null,
            'row_count' => 0,
            'value' => 0.0,
            'period' => '',
            'unit' => '',
            'concept' => '',
            'rules' => collect(),
            'excluded_rules' => collect(),
            'validation_messages' => collect(),
            'allocated' => 0.0,
            'remaining' => 1.0,
            'state' => 'remaining',
            'approval_state' => 'unconfigured',
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function queueItems(StagedSource $source): array
    {
        $source->loadMissing(['submission', 'dataSource', 'rows.exclusions']);
        $sourceSystem = (string) ($source->dataSource?->getAttribute('code') ?? $source->submission?->getAttribute('source_system'));
        $dataSourceId = $source->getAttribute('data_source_id');

        return $source->rows
            ->groupBy(fn (SourceRow $row): string => $row->source_label.'\0'.((string) $row->source_code))
            ->values()
            ->map(function (Collection $rows) use ($sourceSystem, $dataSourceId): array {
                /** @var SourceRow $firstRow */
                $firstRow = $rows->first();
                $matchingRules = $this->matchingRules($sourceSystem, $dataSourceId, $firstRow);
                $rules = $matchingRules
                    ->filter(fn (SourceMappingRule $rule): bool => $this->isEffectiveFor($rule, (string) $firstRow->period))
                    ->values();
                $excludedRules = $matchingRules
                    ->reject(fn (SourceMappingRule $rule): bool => $this->isEffectiveFor($rule, (string) $firstRow->period))
                    ->values();
                $validationMessages = $excludedRules
                    ->map(fn (SourceMappingRule $rule): string => 'Allocation '.$this->formatRule($rule).' is excluded because its effective dates do not cover dataset period '.$firstRow->period.'. Leave the dates blank or choose a range that includes '.$firstRow->period.'.')
                    ->unique()
                    ->values();
                $allocated = round((float) $rules->sum(fn (SourceMappingRule $rule): float => (float) $rule->split_ratio), 8);
                $excluded = round((float) $rows->flatMap->exclusions->where('status', 'APPROVED')->sum('excluded_ratio'), 8);
                $resolved = round($allocated + $excluded, 8);
                $state = $this->state($allocated);
                if ($resolved >= 0.99999 && $allocated > 0 && $excluded > 0) {
                    $state = 'resolved';
                } elseif ($excluded >= 0.99999) {
                    $state = 'excluded';
                }

                return [
                    'source_label' => (string) $firstRow->source_label,
                    'source_code' => $firstRow->source_code !== null ? (string) $firstRow->source_code : null,
                    'row_count' => $rows->count(),
                    'value' => (float) $rows->sum(fn (SourceRow $row): float => (float) $row->value),
                    'period' => (string) $firstRow->period,
                    'unit' => (string) $firstRow->unit,
                    'concept' => (string) $firstRow->concept,
                    'rules' => $rules,
                    'excluded_rules' => $excludedRules,
                    'validation_messages' => $validationMessages,
                    'allocated' => $allocated,
                    'excluded' => $excluded,
                    'resolved' => $resolved,
                    'remaining' => round(max(0, 1 - $resolved), 8),
                    'state' => $state,
                    'approval_state' => $this->approvalState($rules, $state, $validationMessages),
                ];
            })
            ->sortBy(fn (array $item): string => $item['source_label'].'\0'.((string) $item['source_code']))
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, SourceMappingRule>
     */
    private function matchingRules(string $sourceSystem, ?int $dataSourceId, SourceRow $row): Collection
    {
        return SourceMappingRule::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when($dataSourceId !== null, fn ($query) => $query->where('data_source_id', $dataSourceId), fn ($query) => $query->where('source_system', $sourceSystem))
            ->where('source_label', $row->source_label)
            ->whereIn('status', [SourceMappingRuleStatus::Draft, SourceMappingRuleStatus::Approved])
            ->where(function ($query) use ($row): void {
                $query->whereNull('source_code')->orWhere('source_code', $row->source_code);
            })
            ->get();
    }

    private function isEffectiveFor(SourceMappingRule $rule, string $period): bool
    {
        $year = substr($period, 0, 4);
        $periodDate = CarbonImmutable::createFromFormat('Y', $year);

        if ($periodDate === null) {
            return false;
        }

        return ($rule->effective_from === null || ! $periodDate->isBefore($rule->effective_from))
            && ($rule->effective_until === null || ! $periodDate->isAfter($rule->effective_until));
    }

    private function state(float $allocated): string
    {
        if ($allocated > 1.00001) {
            return 'conflict';
        }

        if ($allocated >= 0.99999) {
            return 'configured';
        }

        return $allocated > 0 ? 'partial' : 'remaining';
    }

    /** @param Collection<int, SourceMappingRule> $rules */
    private function approvalState(Collection $rules, string $state, Collection $validationMessages): string
    {
        if ($validationMessages->isNotEmpty()) {
            return 'invalid period';
        }

        if ($state === 'remaining') {
            return 'unconfigured';
        }

        if ($rules->contains(fn (SourceMappingRule $rule): bool => $rule->getRawOriginal('status') === SourceMappingRuleStatus::Draft->value)) {
            return 'draft';
        }

        return 'approved';
    }

    private function formatRule(SourceMappingRule $rule): string
    {
        $dimensions = $rule->getAttribute('icha_dimensions');

        if (! is_array($dimensions)) {
            return $rule->source_label;
        }

        $formattedDimensions = [];
        foreach ($dimensions as $dimension => $code) {
            $formattedDimensions[] = (string) $dimension.'='.(string) $code;
        }

        return $rule->source_label.' ('.implode(', ', $formattedDimensions).')';
    }
}
