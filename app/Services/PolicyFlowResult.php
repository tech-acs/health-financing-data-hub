<?php

namespace App\Services;

use App\Models\StatisticalReleasePackage;

final readonly class PolicyFlowResult
{
    /** @param list<array<string, mixed>> $rows @param list<array<string, mixed>> $incompleteFlowDetails */
    public function __construct(public bool $available, public ?string $reason, public ?StatisticalReleasePackage $release, public array $rows, public int $incompleteFlows = 0, public array $incompleteFlowDetails = []) {}
}
