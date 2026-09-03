<?php

namespace App\Services;

use App\Enums\StatisticalReleasePackageStatus;
use App\Models\ReleasePackageItem;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReleaseOutputService
{
    public function __construct(private readonly StatisticalReleasePackageService $packageService) {}

    public function packageFor(User $user, string $view): ?StatisticalReleasePackage
    {
        abort_unless($user->country_code === config('health_financing.instance.country_code') && $user->hasPermissionTo('view release outputs'), 403);
        $query = StatisticalReleasePackage::query()->with(['items.derivedIndicator.contract', 'items.shaAccount.reconciliationChecks', 'items.shaAccount.rows'])->where('country_code', config('health_financing.instance.country_code'));
        if ($view === 'published') {
            $query->where('status', StatisticalReleasePackageStatus::Approved->value)->where('is_current', true);
        } elseif ($view === 'review') {
            $query->where('status', StatisticalReleasePackageStatus::Review->value);
        } else {
            $query->where('status', StatisticalReleasePackageStatus::Draft->value);
        }

        $package = $query->latest()->first();

        $qualityAssessment = $package?->getAttribute('quality_assessment');
        $qualityAssessment = is_array($qualityAssessment) ? $qualityAssessment : [];

        if ($package !== null && ($qualityAssessment['status'] ?? 'PENDING') === 'PENDING') {
            $package->setAttribute('quality_assessment', $this->packageService->qualityAssessment($package));
        }

        return $package;
    }

    public function history(User $user): array
    {
        abort_unless($user->country_code === config('health_financing.instance.country_code') && $user->hasPermissionTo('view release outputs'), 403);

        return StatisticalReleasePackage::query()->where('country_code', config('health_financing.instance.country_code'))->whereIn('status', [StatisticalReleasePackageStatus::Superseded->value, StatisticalReleasePackageStatus::Withdrawn->value])->latest()->limit(100)->get()->all();
    }

    public function export(User $user): StreamedResponse
    {
        abort_unless($user->country_code === config('health_financing.instance.country_code') && $user->hasPermissionTo('export release outputs'), 403);
        $package = $this->packageFor($user, 'published');
        abort_unless($package !== null, 404, 'No current approved statistical release is available.');
        $rows = [['package_version', 'period', 'geography', 'geography_id', 'geography_name', 'geography_level', 'disease_code', 'disease_classification_version', 'output_type', 'output_code', 'output_version', 'value', 'unit', 'data_type', 'quality_status', 'lineage']];
        foreach ($package->items as $item) {
            if (! $item instanceof ReleasePackageItem) {
                continue;
            }
            $indicator = $item->derivedIndicator;
            if ($indicator !== null) {
                $lineage = is_array($indicator->getAttribute('lineage')) ? $indicator->getAttribute('lineage') : [];
                $rows[] = [$package->version, $indicator->getAttribute('period'), $indicator->getAttribute('geography'), $indicator->getAttribute('geography_id'), $lineage['geography_name'] ?? null, $lineage['geography_level'] ?? null, $indicator->getAttribute('disease_code'), $indicator->getAttribute('disease_classification_version'), 'derived_indicator', $indicator->getAttribute('code'), $indicator->getAttribute('result_version'), $indicator->getAttribute('display_value'), $indicator->getAttribute('unit'), $indicator->getAttribute('data_type'), $indicator->getAttribute('quality_status')?->value, json_encode($indicator->getAttribute('lineage'), JSON_THROW_ON_ERROR)];
            }
        }

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'w');
            foreach ($rows as $row) {
                fputcsv($handle, $row);
            }
            fclose($handle);
        }, 'ethiopia-release-outputs-'.$package->version.'.csv', ['Content-Type' => 'text/csv']);
    }
}
