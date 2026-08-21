<?php

namespace App\Services;

use App\Enums\StatisticalReleasePackageStatus;
use App\Models\StatisticalReleasePackage;

class CurrentReleaseService
{
    public function latestPublishedForInstance(): ?StatisticalReleasePackage
    {
        return StatisticalReleasePackage::query()
            ->select(['id', 'package_id', 'country_code', 'reference_period', 'version', 'status', 'is_current', 'decided_at', 'updated_at'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', StatisticalReleasePackageStatus::Approved)
            ->where('is_current', true)
            ->latest('decided_at')
            ->latest('updated_at')
            ->latest('id')
            ->first();
    }
}
