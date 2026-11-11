<?php

namespace App\Services;

use App\Enums\DisclosureClearanceDecision;
use App\Enums\PresentationAccessLevel;
use App\Enums\PresentationModule;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DisclosureClearance;
use App\Models\PresentationIndicatorFeature;
use App\Models\PresentationModuleFeature;
use App\Models\ReleasePackageItem;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PresentationEvidenceService
{
    public function __construct(private readonly PresentationModuleService $modules, private readonly ReleaseOutputService $outputs) {}

    /** @return Collection<int, StatisticalReleasePackage> */
    public function eligiblePackages(): Collection
    {
        return StatisticalReleasePackage::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', StatisticalReleasePackageStatus::Approved)
            ->where('is_current', true)
            ->with('items.derivedIndicator.contract')
            ->latest('decided_at')
            ->get()->filter(fn (StatisticalReleasePackage $package): bool => $this->outputs->canPresent($package))->values();
    }

    /** @param list<int> $packageIds */
    public function feature(User $administrator, PresentationModule|string $module, array $packageIds): void
    {
        Gate::forUser($administrator)->authorize('manage:presentation-modules');
        $moduleValue = $module instanceof PresentationModule ? $module->value : $module;
        $definition = $this->modules->definitions()[$moduleValue] ?? null;
        if ($definition === null || (! $this->modules->setting($moduleValue)->enabled && $packageIds !== [])) {
            throw ValidationException::withMessages(['module' => 'The selected presentation module is unavailable.']);
        }

        $eligibleIds = $this->eligiblePackages()->whereIn('id', $packageIds)->pluck('id')->all();
        if (count($eligibleIds) !== count(array_unique($packageIds))) {
            throw ValidationException::withMessages(['packages' => 'Only approved current packages from the configured country can be featured.']);
        }

        DB::transaction(function () use ($administrator, $eligibleIds, $moduleValue): void {
            PresentationModuleFeature::query()->where('country_code', config('health_financing.instance.country_code'))->where('module', $moduleValue)->delete();
            foreach (array_values(array_unique($eligibleIds)) as $position => $packageId) {
                PresentationModuleFeature::create(['country_code' => config('health_financing.instance.country_code'), 'module' => $moduleValue, 'statistical_release_package_id' => $packageId, 'selected_by_user_id' => $administrator->id, 'position' => $position]);
            }
        });
    }

    /** @param array<string, array{enabled: bool, access_level: string}> $changes @param array<string, list<int>> $selections */
    /** @param array<string, array<int, int>> $indicatorSelections */
    public function save(User $administrator, array $changes, array $selections, array $indicatorSelections = []): void
    {
        Gate::forUser($administrator)->authorize('manage:presentation-modules');

        DB::transaction(function () use ($administrator, $changes, $selections, $indicatorSelections): void {
            $this->modules->update($administrator, $changes);
            foreach ($this->modules->definitions() as $module => $definition) {
                $packageIds = ($changes[$module]['enabled'] ?? false) ? ($selections[$module] ?? []) : [];
                $this->feature($administrator, $module, $packageIds);
            }
            $this->featureIndicators($administrator, $indicatorSelections);
        });
    }

    /** @param array<int|string, list<int>> $selections */
    public function featureIndicators(User $administrator, array $selections): void
    {
        Gate::forUser($administrator)->authorize('manage:presentation-modules');
        $packageIds = array_unique([...array_map('intval', array_keys($selections)), ...PresentationIndicatorFeature::query()->pluck('statistical_release_package_id')->map(fn (int $id): int => $id)->all()]);
        foreach ($packageIds as $packageId) {
            $indicatorIds = $selections[$packageId] ?? $selections[(string) $packageId] ?? [];
            $package = StatisticalReleasePackage::query()->where('country_code', config('health_financing.instance.country_code'))->where('status', StatisticalReleasePackageStatus::Approved)->where('is_current', true)->findOrFail((int) $packageId);
            if (! $this->outputs->canPresent($package)) {
                throw ValidationException::withMessages(['packages' => 'Source authorization no longer permits this package to be featured.']);
            }
            $eligibleIds = $package->items()->where('output_type', 'derived_indicator')->whereIn('derived_indicator_id', $indicatorIds)->pluck('derived_indicator_id')->all();
            if (count($eligibleIds) !== count(array_unique($indicatorIds))) {
                throw ValidationException::withMessages(['indicators' => 'Only indicators included in the approved current package can be discovered.']);
            }
            PresentationIndicatorFeature::query()->where('statistical_release_package_id', $package->id)->delete();
            foreach (array_unique($eligibleIds) as $indicatorId) {
                PresentationIndicatorFeature::create(['country_code' => $package->country_code, 'statistical_release_package_id' => $package->id, 'derived_indicator_id' => $indicatorId, 'selected_by_user_id' => $administrator->id]);
            }
        }
    }

    public function setFeaturedIndicator(User $administrator, ?int $indicatorId): void
    {
        Gate::forUser($administrator)->authorize('manage:presentation-modules');
        $setting = $this->modules->setting(PresentationModule::ExecutivePolicyDashboard);
        if ($indicatorId !== null && ! ReleasePackageItem::query()->whereIn('statistical_release_package_id', $this->eligiblePackages()->pluck('id'))->where('output_type', 'derived_indicator')->where('derived_indicator_id', $indicatorId)->exists()) {
            throw ValidationException::withMessages(['featuredIndicatorId' => 'The initial KPI must be included in an approved current release.']);
        }
        $setting->update(['featured_indicator_id' => $indicatorId, 'updated_by_user_id' => $administrator->id]);
    }

    public function resolve(?User $user, PresentationModule|string $module, ?string $releaseVersion = null, string $operation = 'reuse'): PresentationEvidenceResult
    {
        $setting = $this->modules->setting($module);
        if (! $setting->enabled) {
            return new PresentationEvidenceResult(false, 'This presentation module is not available.', null, [], []);
        }
        $moduleValue = $module instanceof PresentationModule ? $module->value : $module;
        if ($setting->getRawOriginal('access_level') === PresentationAccessLevel::Authenticated->value) {
            if ($user === null) {
                return new PresentationEvidenceResult(false, 'Sign-in is required to access this evidence.', null, [], []);
            }
            if (! $user->hasVerifiedEmail()) {
                return new PresentationEvidenceResult(false, 'Email verification is required to access this evidence.', null, [], []);
            }
            if ($user->country_code !== config('health_financing.instance.country_code')) {
                return new PresentationEvidenceResult(false, 'This evidence is unavailable outside the configured country.', null, [], []);
            }
            if (! Gate::forUser($user)->allows($setting->view_permission)) {
                return new PresentationEvidenceResult(false, 'You do not have permission to access this evidence.', null, [], []);
            }
        }
        $features = PresentationModuleFeature::query()
            ->with(['package.items'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('module', $moduleValue)
            ->orderBy('position')
            ->get();
        $packages = $features
            ->map(fn (PresentationModuleFeature $feature): ?StatisticalReleasePackage => $feature->package)
            ->filter(fn (?StatisticalReleasePackage $package): bool => $package !== null
                && $package->getRawOriginal('country_code') === config('health_financing.instance.country_code')
                && $package->getRawOriginal('status') === StatisticalReleasePackageStatus::Approved->value
                && (bool) $package->getRawOriginal('is_current')
                && $this->outputs->canPresent($package, $operation))
            ->values();
        if ($releaseVersion !== null && $releaseVersion !== '') {
            $selectedPackage = $packages->first(fn (StatisticalReleasePackage $package): bool => $package->version === $releaseVersion);
            if ($selectedPackage === null) {
                return new PresentationEvidenceResult(false, 'The selected release is not available for this presentation module.', null, [], [], ['The selected release is not available for this presentation module.']);
            }
            $packages = collect([$selectedPackage]);
        }
        if ($packages->isEmpty()) {
            return new PresentationEvidenceResult(false, 'No featured evidence is available for this module.', null, [], [], ['No featured evidence is available for this module.']);
        }

        $audience = $setting->getRawOriginal('access_level') === PresentationAccessLevel::Public->value ? 'public' : 'private';
        $items = [];
        $reasons = [];
        foreach ($packages as $package) {
            foreach ($package->items as $item) {
                if (! $this->moduleSupportsOutput($moduleValue, $item->output_type)) {
                    $reasons[] = 'This output is incompatible with the selected presentation module.';

                    continue;
                }
                if ($audience === 'public' && $item->output_type === 'sha_account') {
                    $clearance = DisclosureClearance::query()->where('statistical_release_package_id', $package->id)->where('output_type', 'sha_account')->where('output_id', $item->sha_account_id)->where('audience', 'public')->latest('reviewed_at')->first();
                    if (! in_array($moduleValue, [PresentationModule::MatrixTables->value, PresentationModule::ExecutivePolicyDashboard->value], true) || $clearance === null || $clearance->getRawOriginal('decision') !== DisclosureClearanceDecision::Cleared->value || ($clearance->getRawOriginal('re_review_at') !== null && Carbon::parse((string) $clearance->getRawOriginal('re_review_at'))->isPast())) {
                        $reasons[] = 'Source-level evidence is not available through public presentation modules.';

                        continue;
                    }
                }
                if ($item->output_type === 'derived_indicator' && $item->derivedIndicator?->is_restricted) {
                    $clearance = DisclosureClearance::query()->where('statistical_release_package_id', $package->id)->where('output_type', 'derived_indicator')->where('output_id', $item->derived_indicator_id)->where('audience', $audience)->latest('reviewed_at')->first();
                    if ($clearance === null || $clearance->getRawOriginal('decision') !== DisclosureClearanceDecision::Cleared->value || ($clearance->getRawOriginal('re_review_at') !== null && Carbon::parse((string) $clearance->getRawOriginal('re_review_at'))->isPast())) {
                        $reasons[] = 'Restricted evidence has no valid disclosure clearance for this audience.';

                        continue;
                    }
                }
                $items[] = $item;
            }
        }

        $reasons = array_values(array_unique($reasons));

        $safePackages = $packages->map(function (StatisticalReleasePackage $package) use ($items): StatisticalReleasePackage {
            $safePackage = clone $package;
            $safePackage->setRelation('items', $package->items->filter(fn (ReleasePackageItem $item): bool => in_array($item, $items, true))->values());

            return $safePackage;
        })->all();

        return new PresentationEvidenceResult($items !== [], $items === [] ? 'No evidence is available for this audience.' : null, $safePackages[0] ?? null, $items, $reasons, $safePackages);
    }

    private function moduleSupportsOutput(string $module, string $outputType): bool
    {
        return match ($module) {
            PresentationModule::MatrixTables->value => $outputType === 'sha_account',
            PresentationModule::IndicatorExplorer->value => $outputType === 'derived_indicator',
            default => in_array($outputType, ['sha_account', 'derived_indicator'], true),
        };
    }
}
