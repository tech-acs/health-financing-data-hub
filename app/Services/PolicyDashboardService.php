<?php

namespace App\Services;

use App\Enums\PresentationModule;
use App\Enums\ShaAccountStatus;
use App\Models\AuthorizationEvent;
use App\Models\DerivedIndicator;
use App\Models\PresentationDashboardKpi;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccountRow;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PolicyDashboardService
{
    public function __construct(private readonly PresentationEvidenceService $evidence, private readonly PresentationModuleService $modules) {}

    public function dashboard(?User $user): PolicyDashboardResult
    {
        $evidence = $this->evidence->resolve($user, PresentationModule::ExecutivePolicyDashboard);
        if (! $evidence->available || $evidence->package === null) {
            return new PolicyDashboardResult(false, $evidence->reason ?? 'Policy dashboard evidence is unavailable.', null, [], [], [], [], [], $evidence->unavailableReasons);
        }

        $package = $evidence->package;
        $items = collect($package->items);
        $featuredIndicatorId = $this->modules->setting(PresentationModule::ExecutivePolicyDashboard)->featured_indicator_id;
        $indicator = null;
        foreach ($items as $item) {
            $candidate = $item instanceof ReleasePackageItem ? $item->getRelationValue('derivedIndicator') : null;
            if ($candidate instanceof DerivedIndicator && ($featuredIndicatorId === null || $item->derived_indicator_id === $featuredIndicatorId)) {
                $indicator = $candidate;

                break;
            }
        }
        if (! $indicator instanceof DerivedIndicator) {
            foreach ($items as $item) {
                $candidate = $item instanceof ReleasePackageItem ? $item->getRelationValue('derivedIndicator') : null;
                if ($candidate instanceof DerivedIndicator) {
                    $indicator = $candidate;

                    break;
                }
            }
        }
        $accountIds = $items->filter(fn ($item): bool => $item instanceof ReleasePackageItem && $item->output_type === 'sha_account' && $item->sha_account_id !== null)->pluck('sha_account_id');
        $referencePeriods = $package->reference_periods ?: [$package->reference_period];
        $rows = ShaAccountRow::query()->with('account')->whereIn('sha_account_id', $accountIds)->whereHas('account', function ($query) use ($referencePeriods): void {
            $query->where('country_code', config('health_financing.instance.country_code'))
                ->where('status', ShaAccountStatus::Approved)
                ->whereIn('period', $referencePeriods);
        })->get();
        if (! $indicator instanceof DerivedIndicator || $rows->isEmpty()) {
            return new PolicyDashboardResult(false, 'The release does not contain the outputs required for the policy dashboard.', $package, [], [], [], [], [], ['The OOP/CHE indicator and SHA flow outputs are not both available.']);
        }

        $fundFlow = [];
        $heatmap = [];
        $trend = [];
        $incompleteFlows = 0;
        $incompleteFlowDetails = [];
        foreach ($rows as $row) {
            if ($row->value === null || blank($row->getAttribute('expenditure_type'))) {
                $incompleteFlows++;
                $incompleteFlowDetails[] = ['fs' => $row->fs, 'hf' => $row->hf, 'hp' => $row->hp, 'hc' => $row->hc, 'value' => $row->value, 'reason' => 'Value or expenditure type is unavailable.'];

                continue;
            }
            if (blank($row->fs) || blank($row->hf) || blank($row->hp) || blank($row->hc)) {
                $incompleteFlows++;
                $incompleteFlowDetails[] = ['fs' => $row->fs, 'hf' => $row->hf, 'hp' => $row->hp, 'hc' => $row->hc, 'value' => $row->value, 'reason' => 'One or more flow axes are unavailable.'];

                continue;
            }
            $value = BigDecimal::of((string) $row->value);
            $fundFlow[$row->fs][$row->hf][$row->hp][$row->hc] = $this->add($fundFlow[$row->fs][$row->hf][$row->hp][$row->hc] ?? null, $value);
            $heatmap[$row->hc][$row->hp] = $this->add($heatmap[$row->hc][$row->hp] ?? null, $value);
            $period = $row->account?->getAttribute('period') ?? 'unknown';
            $type = $row->expenditure_type ?? 'CURRENT';
            $trend[$period][$type] = $this->add($trend[$period][$type] ?? null, $value);
        }

        $rules = $indicator->contract?->getAttribute('quality_rules');
        $target = is_array($rules) ? ($rules['target'] ?? null) : null;

        $displayValue = $indicator->getAttribute('display_value');

        $allowedIndicatorIds = collect($evidence->items)->filter(fn (ReleasePackageItem $item): bool => $item->output_type === 'derived_indicator')->pluck('derived_indicator_id');
        $curated = PresentationDashboardKpi::query()->with('indicator.contract')->where('statistical_release_package_id', $package->id)->whereIn('derived_indicator_id', $allowedIndicatorIds)->orderBy('position')->get();
        $kpis = $curated->map(fn (PresentationDashboardKpi $kpi): array => $this->formatKpi($kpi->indicator, $kpi->editorial_label, $kpi->editorial_explanation, $kpi->target, $kpi->warning_threshold, $kpi->target_scope))->all();
        if ($kpis === []) {
            $kpis = [$this->formatKpi($indicator, null, null, $target, null, null)];
        }

        return new PolicyDashboardResult(true, null, $package, $kpis[0], $kpis, $this->formatTree($fundFlow), $this->formatTree($heatmap), $this->formatTree($trend), is_array($package->getAttribute('limitations')) ? array_values($package->getAttribute('limitations')) : [], $incompleteFlows, $incompleteFlowDetails);
    }

    /** @param list<array<string, mixed>> $configurations */
    public function saveDashboardKpis(User $administrator, array $configurations): void
    {
        Gate::forUser($administrator)->authorize('manage presentation modules');
        $dashboardEvidence = $this->evidence->resolve($administrator, PresentationModule::ExecutivePolicyDashboard);
        $eligiblePackages = $this->evidence->eligiblePackages()->filter(fn ($package): bool => $dashboardEvidence->package?->id === $package->id)->keyBy('id');
        $validated = validator(['configurations' => $configurations], [
            'configurations' => ['array'],
            'configurations.*.package_id' => ['required', 'integer'],
            'configurations.*.indicator_id' => ['required', 'integer'],
            'configurations.*.position' => ['required', 'integer', 'min:0'],
            'configurations.*.editorial_label' => ['nullable', 'string', 'max:255'],
            'configurations.*.editorial_explanation' => ['nullable', 'string', 'max:2000'],
            'configurations.*.target' => ['nullable', 'numeric'],
            'configurations.*.warning_threshold' => ['nullable', 'numeric'],
            'configurations.*.target_scope' => ['nullable', 'string', 'in:national,international'],
        ])->validate()['configurations'];
        foreach ($validated as $configuration) {
            if (($configuration['target'] ?? null) !== null && ($configuration['target_scope'] ?? null) === null) {
                throw ValidationException::withMessages(['configurations' => 'Every target must declare a national or international scope.']);
            }
            if (($configuration['warning_threshold'] ?? null) !== null && ($configuration['target'] ?? null) === null) {
                throw ValidationException::withMessages(['configurations' => 'Every warning threshold must have a target.']);
            }
            if (is_numeric($configuration['warning_threshold'] ?? null) && is_numeric($configuration['target'] ?? null) && (float) $configuration['warning_threshold'] > (float) $configuration['target']) {
                throw ValidationException::withMessages(['configurations' => 'Warning thresholds must not exceed their target.']);
            }
            $package = $eligiblePackages->get($configuration['package_id']);
            if ($package === null || ! $package->items->contains(fn ($item): bool => $item->getAttribute('output_type') === 'derived_indicator' && $item->getAttribute('derived_indicator_id') === $configuration['indicator_id']) || ! collect($dashboardEvidence->items)->contains(fn (ReleasePackageItem $item): bool => $item->output_type === 'derived_indicator' && $item->derived_indicator_id === $configuration['indicator_id'])) {
                throw ValidationException::withMessages(['configurations' => 'Every dashboard KPI must belong to an eligible release package.']);
            }
        }
        $duplicatePositions = collect($validated)->groupBy(fn (array $configuration): string => $configuration['package_id'].':'.$configuration['position'])->filter(fn ($configurations): bool => $configurations->count() > 1);
        if ($duplicatePositions->isNotEmpty()) {
            throw ValidationException::withMessages(['configurations' => 'Dashboard KPI positions must be unique within a release package.']);
        }
        $before = PresentationDashboardKpi::query()->whereIn('statistical_release_package_id', $eligiblePackages->keys())->orderBy('position')->get()->map(fn (PresentationDashboardKpi $kpi): array => $kpi->only(['statistical_release_package_id', 'derived_indicator_id', 'position', 'editorial_label', 'editorial_explanation', 'target', 'warning_threshold', 'target_scope']))->all();
        DB::transaction(function () use ($administrator, $validated, $eligiblePackages, $before): void {
            PresentationDashboardKpi::query()->whereIn('statistical_release_package_id', $eligiblePackages->keys())->delete();
            foreach ($validated as $configuration) {
                PresentationDashboardKpi::create(['country_code' => config('health_financing.instance.country_code'), 'statistical_release_package_id' => $configuration['package_id'], 'derived_indicator_id' => $configuration['indicator_id'], 'position' => $configuration['position'], 'editorial_label' => $configuration['editorial_label'] ?? null, 'editorial_explanation' => $configuration['editorial_explanation'] ?? null, 'target' => $configuration['target'] ?? null, 'warning_threshold' => $configuration['warning_threshold'] ?? null, 'target_scope' => $configuration['target_scope'] ?? null, 'selected_by_user_id' => $administrator->id]);
            }
            AuthorizationEvent::create(['event_type' => 'dashboard_kpis_updated', 'actor_user_id' => $administrator->id, 'country_code' => config('health_financing.instance.country_code'), 'role' => 'presentation-module', 'actions' => ['before' => $before, 'after' => $validated], 'reason' => 'Executive dashboard KPI curation changed.']);
        });
    }

    public function flow(?User $user, ?string $focus = null): PolicyFlowResult
    {
        $dashboard = $this->dashboard($user);
        if (! $dashboard->available) {
            return new PolicyFlowResult(false, $dashboard->reason, $dashboard->release, [], $dashboard->incompleteFlows, $dashboard->incompleteFlowDetails);
        }
        $rows = [];
        foreach ($dashboard->fundFlow as $fs => $hfs) {
            foreach ($hfs as $hf => $hps) {
                foreach ($hps as $hp => $hcs) {
                    foreach ($hcs as $hc => $value) {
                        $path = implode(' > ', [$fs, $hf, $hp, $hc]);
                        $rows[] = ['path' => $path, 'fs' => $fs, 'hf' => $hf, 'hp' => $hp, 'hc' => $hc, 'value' => $value];
                    }
                }
            }
        }
        $rows = array_values(array_filter($rows, fn (array $row): bool => $focus === null || $focus === '' || str_contains($row['path'], $focus)));
        $total = collect($rows)->reduce(fn (BigDecimal $total, array $row): BigDecimal => $total->plus(BigDecimal::of((string) $row['value'])), BigDecimal::zero());
        foreach ($rows as &$row) {
            $row['share'] = $total->isZero() ? '0.00' : BigDecimal::of((string) $row['value'])->dividedBy($total, 8, RoundingMode::HalfUp)->multipliedBy('100')->toScale(2, RoundingMode::HalfUp)->__toString();
        }

        return new PolicyFlowResult(true, null, $dashboard->release, $rows, $dashboard->incompleteFlows, $dashboard->incompleteFlowDetails);
    }

    private function add(?BigDecimal $current, BigDecimal $value): BigDecimal
    {
        return ($current ?? BigDecimal::zero())->plus($value);
    }

    private function formatKpi(?DerivedIndicator $indicator, ?string $editorialLabel, ?string $editorialExplanation, mixed $target, mixed $warningThreshold, ?string $targetScope): array
    {
        $value = $indicator?->getAttribute('display_value') ?? $indicator?->value;
        $status = 'Unavailable';
        if ($target === null) {
            $status = 'Unavailable: No target is configured.';
        } elseif ($targetScope !== null && $indicator !== null && in_array($indicator->geography, ['national', 'international'], true) && $targetScope !== $indicator->geography) {
            $status = 'Unavailable: Target scope does not match indicator geography.';
        } elseif ($indicator !== null && is_numeric($value) && is_numeric($target) && ($targetScope === null || in_array($targetScope, ['national', 'international'], true))) {
            $status = (float) $value > (float) $target ? 'Above target' : 'Within target';
            if (is_numeric($warningThreshold) && (float) $value > (float) $warningThreshold && (float) $value <= (float) $target) {
                $status = 'Warning';
            }
        }

        return ['code' => $indicator?->code, 'title' => $editorialLabel ?? $indicator?->contract?->getAttribute('title') ?? $indicator?->code, 'editorial_label' => $editorialLabel, 'editorial_explanation' => $editorialExplanation, 'value' => $value, 'unit' => $indicator?->unit, 'quality' => $indicator?->getRawOriginal('quality_status'), 'period' => $indicator?->period, 'target' => is_numeric($target) ? number_format((float) $target, 2, '.', '') : null, 'warning_threshold' => is_numeric($warningThreshold) ? number_format((float) $warningThreshold, 2, '.', '') : null, 'target_scope' => $targetScope, 'status' => $status, 'lineage' => $indicator === null ? [] : ($indicator->lineage ?? []), 'limitations' => $indicator === null ? [] : ($indicator->limitations ?? [])];
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    private function formatTree(array $values): array
    {
        foreach ($values as $key => $value) {
            $values[$key] = $value instanceof BigDecimal ? $value->toScale(2)->__toString() : (is_array($value) ? $this->formatTree($value) : $value);
        }

        return $values;
    }
}
