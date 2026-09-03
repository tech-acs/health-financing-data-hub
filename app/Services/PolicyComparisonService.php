<?php

namespace App\Services;

use App\Enums\PresentationModule;
use App\Models\DerivedIndicator;
use App\Models\ReleasePackageItem;
use App\Models\User;

class PolicyComparisonService
{
    public function __construct(private readonly PresentationEvidenceService $evidence) {}

    /** @param array<string, mixed> $filters */
    public function compare(?User $user, array $filters = []): PolicyComparisonResult
    {
        $evidence = $this->evidence->resolve($user, PresentationModule::ExecutivePolicyDashboard);
        if (! $evidence->available || $evidence->package === null) {
            return new PolicyComparisonResult(false, $evidence->reason ?? 'Policy comparison evidence is unavailable.', null, [], [], [], $evidence->unavailableReasons);
        }

        $periodFilter = $this->values($filters['periods'] ?? $filters['period'] ?? null);
        $geographyFilter = $this->values($filters['geographies'] ?? $filters['geography'] ?? null);
        $rows = [];
        $periods = [];
        $geographies = [];
        foreach ($evidence->packages !== [] ? $evidence->packages : [$evidence->package] as $package) {
            foreach ($package->items as $item) {
                if (! $item instanceof ReleasePackageItem || $item->output_type !== 'derived_indicator') {
                    continue;
                }
                $indicator = $item->getRelationValue('derivedIndicator');
                if (! $indicator instanceof DerivedIndicator) {
                    continue;
                }
                $period = (string) $indicator->period;
                $geography = (string) $indicator->geography;
                $periods[$period] = true;
                $geographies[$geography] = true;
                if (($periodFilter !== [] && ! in_array($period, $periodFilter, true)) || ($geographyFilter !== [] && ! in_array($geography, $geographyFilter, true))) {
                    continue;
                }
                $rows[] = ['code' => $indicator->code, 'title' => $indicator->contract?->getAttribute('title') ?? $indicator->code, 'period' => $period, 'geography' => $geography, 'value' => $indicator->getAttribute('display_value') ?? $indicator->value, 'unit' => $indicator->unit, 'quality' => $indicator->getRawOriginal('quality_status'), 'lineage' => $indicator->lineage ?? [], 'limitations' => $indicator->limitations ?? [], 'release' => $package->version, 'release_id' => $package->id];
            }
        }

        return new PolicyComparisonResult(true, null, $evidence->package, array_keys($periods), array_keys($geographies), $rows, $evidence->unavailableReasons);
    }

    /** @return list<string> */
    private function values(mixed $value): array
    {
        return array_values(array_filter(array_map('strval', is_array($value) ? $value : ($value === null || $value === '' ? [] : [$value]))));
    }
}
