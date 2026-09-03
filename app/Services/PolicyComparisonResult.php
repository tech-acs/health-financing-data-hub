<?php

namespace App\Services;

use App\Models\StatisticalReleasePackage;

final readonly class PolicyComparisonResult
{
    /** @param list<string> $periods @param list<string> $geographies @param list<array<string, mixed>> $rows @param list<string> $limitations */
    public function __construct(public bool $available, public ?string $reason, public ?StatisticalReleasePackage $package, public array $periods, public array $geographies, public array $rows, public array $limitations = []) {}
}
