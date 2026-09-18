<?php

namespace App\Services;

use App\Models\IchaClassification;
use App\Models\IndicatorContractPreset;
use App\Models\Role;
use App\Models\SourceOwnerType;
use Spatie\Permission\Models\Permission;

class InstallationPrerequisiteService
{
    /**
     * @return array<int, string>
     */
    public function missing(): array
    {
        $missing = [];

        if (! Role::query()->where('name', 'administrator')->where('guard_name', 'web')->exists()
            || ! Permission::query()->where('name', 'manage:roles')->where('guard_name', 'web')->exists()) {
            $missing[] = 'Application roles and permissions';
        }

        if (SourceOwnerType::query()->whereIn('name', [
            'Government ministry',
            'Government agency',
            'Development partner',
            'External reference',
        ])->count() !== 4) {
            $missing[] = 'Source owner types';
        }

        if (IchaClassification::query()
            ->where('verification_status', 'VERIFIED')
            ->whereIn('dimension', ['HC', 'HP', 'HF', 'FS', 'FA', 'FP', 'AGE', 'SEX', 'SES', 'DIS', 'HK'])
            ->distinct('dimension')
            ->count('dimension') !== 11) {
            $missing[] = 'SHA 2011 health-account classifications';
        }

        if (! IndicatorContractPreset::query()->exists()) {
            $missing[] = 'Indicator contract presets';
        }

        return $missing;
    }
}
