<?php

namespace App\Services;

use App\Enums\StatisticalReleasePackageStatus;
use App\Models\ShaAccount;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReleaseOutputService
{
    public function __construct(private readonly StatisticalReleasePackageService $packageService, private readonly ShaAccountService $accounts, private readonly ReleaseAuthorizationImpactService $impact) {}

    public function packageFor(User $user, StatisticalReleasePackage $package): StatisticalReleasePackage
    {
        abort_unless($user->country_code === config('health_financing.instance.country_code') && $user->hasPermissionTo('view:release-outputs'), 403);
        abort_unless($package->country_code === config('health_financing.instance.country_code'), 404);
        abort_unless($this->canPresent($package), 403, 'This release is unavailable pending source authorization review.');
        $package->load(['items.derivedIndicator.contract', 'items.shaAccount.reconciliationChecks', 'items.shaAccount.rows']);

        $qualityAssessment = $package->getAttribute('quality_assessment');
        $qualityAssessment = is_array($qualityAssessment) ? $qualityAssessment : [];

        if (($qualityAssessment['status'] ?? 'PENDING') === 'PENDING') {
            $package->setAttribute('quality_assessment', $this->packageService->qualityAssessment($package));
        }

        return $package;
    }

    public function canPresent(StatisticalReleasePackage $package, string $operation = 'reuse'): bool
    {
        if ($package->country_code !== config('health_financing.instance.country_code')) {
            return false;
        }
        $affected = $package->getAttribute('affected_dependencies');
        if (is_array($affected) && collect($affected)->contains(fn ($item): bool => is_array($item) && ($item['reason'] ?? null) === 'source_authorization_withdrawn')) {
            return false;
        }

        $package->loadMissing('items.derivedIndicator');
        foreach ($package->items as $item) {
            $accountIds = collect($item->derivedIndicator?->getAttribute('dependency_manifest') ?? [])->pluck('sha_account_id')
                ->filter()->push($item->sha_account_id)->filter()->unique();
            foreach ($accountIds as $accountId) {
                $account = ShaAccount::query()->where('country_code', $package->country_code)->find($accountId);
                if ($account === null) {
                    return false;
                }
                if (! $this->accounts->canDisclose($account) || ! $this->accounts->canDisclose($account, $operation)) {
                    if (! $this->accounts->canDisclose($account)) {
                        $this->impact->flagAccountForReview($account);
                    }

                    return false;
                }
            }
        }

        return true;
    }

    public function history(User $user): array
    {
        abort_unless($user->country_code === config('health_financing.instance.country_code') && $user->hasPermissionTo('view:release-outputs'), 403);

        return StatisticalReleasePackage::query()->where('country_code', config('health_financing.instance.country_code'))
            ->where(fn ($query) => $query->whereIn('status', [StatisticalReleasePackageStatus::Superseded->value, StatisticalReleasePackageStatus::Withdrawn->value])
                ->orWhere(fn ($query) => $query->where('is_current', false)->whereNotNull('affected_dependencies')))
            ->latest()->limit(100)->get()
            ->map(function (StatisticalReleasePackage $package): StatisticalReleasePackage {
                $affected = $package->getAttribute('affected_dependencies');
                if (collect($affected)->contains(fn ($item): bool => is_array($item) && ($item['reason'] ?? null) === 'source_authorization_withdrawn')) {
                    $package->setAttribute('included_outputs', []);
                    $package->setAttribute('dependency_manifest', []);
                    $package->setAttribute('provenance', []);
                    $package->setAttribute('quality_assessment', []);
                }

                return $package;
            })->all();
    }

    public function export(User $user, ?StatisticalReleasePackage $package = null): StreamedResponse
    {
        abort_unless($user->country_code === config('health_financing.instance.country_code') && $user->hasPermissionTo('export:release-outputs'), 403);
        if ($package === null) {
            $package = StatisticalReleasePackage::query()
                ->where('country_code', config('health_financing.instance.country_code'))
                ->where('status', StatisticalReleasePackageStatus::Approved->value)
                ->where('is_current', true)
                ->latest()
                ->first();
        }
        abort_unless($package instanceof StatisticalReleasePackage, 404, 'No current approved statistical release is available.');
        $package = $this->packageFor($user, $package);
        abort_unless($this->canPresent($package, 'export'), 403);
        abort_unless(StatisticalReleasePackageStatus::tryFrom((string) $package->getRawOriginal('status')) === StatisticalReleasePackageStatus::Approved && $package->is_current, 404, 'Only the current approved statistical release can be exported.');
        $rows = [['package_version', 'period', 'geography', 'geography_id', 'geography_name', 'geography_level', 'disease_code', 'disease_classification_version', 'output_type', 'output_code', 'output_version', 'value', 'unit', 'data_type', 'quality_status', 'lineage']];
        foreach ($package->items as $item) {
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
