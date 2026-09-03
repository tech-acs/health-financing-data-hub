<?php

namespace App\Services;

use App\Models\StatisticalReleasePackage;

final readonly class IndicatorExplorerResult
{
    /** @param list<array<string, mixed>> $rows @param list<string> $periods @param list<string> $geographies @param list<string> $domains @param list<string> $indicators @param list<string> $unavailableReasons @param list<string> $diseases */
    public function __construct(
        public bool $available,
        public ?string $reason,
        public ?StatisticalReleasePackage $package,
        public array $rows,
        public array $periods,
        public array $geographies,
        public array $domains,
        public array $indicators,
        public array $unavailableReasons = [],
        public array $diseases = [],
    ) {}
}
