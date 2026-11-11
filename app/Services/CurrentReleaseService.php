<?php

namespace App\Services;

use App\Enums\StatisticalReleasePackageStatus;
use App\Models\StatisticalReleasePackage;

class CurrentReleaseService
{
    public function __construct(private readonly ReleaseOutputService $outputs) {}

    public function latestPublishedForInstance(): ?StatisticalReleasePackage
    {
        return StatisticalReleasePackage::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', StatisticalReleasePackageStatus::Approved)
            ->where('is_current', true)
            ->latest('decided_at')
            ->latest('updated_at')
            ->latest('id')
            ->cursor()->first(fn (StatisticalReleasePackage $package): bool => $this->outputs->canPresent($package));
    }
}
