<?php

namespace App\Services;

use App\Models\ReleasePackageItem;
use App\Models\StatisticalReleasePackage;

final readonly class PresentationEvidenceResult
{
    /** @param list<ReleasePackageItem> $items @param list<string> $unavailableReasons @param list<StatisticalReleasePackage> $packages */
    public function __construct(
        public bool $available,
        public ?string $reason,
        public ?StatisticalReleasePackage $package,
        public array $items,
        public array $unavailableReasons,
        public array $packages = [],
    ) {}
}
