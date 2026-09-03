<?php

namespace App\Services;

use App\Models\StatisticalReleasePackage;

final readonly class MatrixGridResult
{
    /** @param array<string, array<string, array<string, mixed>>> $cells @param list<array<string, mixed>> $rows @param list<string> $columns */
    public function __construct(
        public bool $available,
        public ?string $reason,
        public ?StatisticalReleasePackage $package,
        public array $rows,
        public array $columns,
        public array $cells,
        public string $matrix = 'hc_hp',
        public string $rowLabel = 'Health care function',
        public string $columnLabel = 'Health care provider',
        public string $valuation = 'local',
        /** @var list<array<string, mixed>> */
        public array $dependencies = [],
        /** @var list<string> */
        public array $unavailableReasons = [],
        public int $displayPrecision = 2,
        /** @var array<string, string> */
        public array $columnLabels = [],
    ) {}
}
