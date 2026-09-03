<?php

namespace App\Services;

use App\Models\StatisticalReleasePackage;

final readonly class PolicyDashboardResult
{
    /** @param array<string, mixed> $kpi @param list<array<string, mixed>> $kpis @param array<string, mixed> $fundFlow @param array<string, mixed> $heatmap @param array<string, mixed> $trend @param list<string> $limitations */
    public function __construct(
        public bool $available,
        public ?string $reason,
        public ?StatisticalReleasePackage $release,
        public array $kpi,
        public array $kpis,
        public array $fundFlow,
        public array $heatmap,
        public array $trend,
        public array $limitations = [],
        public int $incompleteFlows = 0,
        /** @var list<array<string, mixed>> */
        public array $incompleteFlowDetails = [],
    ) {}
}
