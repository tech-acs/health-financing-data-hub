<?php

namespace App\Services;

use App\Enums\PresentationModule;
use App\Models\DerivedIndicator;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccountRow;
use App\Models\User;
use Brick\Math\BigDecimal;

class PolicyDashboardService
{
    public function __construct(private readonly PresentationEvidenceService $evidence, private readonly PresentationModuleService $modules) {}

    public function dashboard(?User $user): PolicyDashboardResult
    {
        $evidence = $this->evidence->resolve($user, PresentationModule::ExecutivePolicyDashboard);
        if (! $evidence->available || $evidence->package === null) {
            return new PolicyDashboardResult(false, $evidence->reason ?? 'Policy dashboard evidence is unavailable.', null, [], [], [], [], $evidence->unavailableReasons);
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
        $accountIds = $items->filter(fn ($item): bool => $item instanceof ReleasePackageItem && $item->output_type === 'sha_account' && $item->sha_account_id !== null)->pluck('sha_account_id');
        $rows = ShaAccountRow::query()->with('account')->whereIn('sha_account_id', $accountIds)->whereHas('account', fn ($query) => $query->where('country_code', config('health_financing.instance.country_code')))->get();
        if (! $indicator instanceof DerivedIndicator || $indicator->code !== 'OOP_CHE' || $rows->isEmpty()) {
            return new PolicyDashboardResult(false, 'The release does not contain the outputs required for the policy dashboard.', $package, [], [], [], [], ['The OOP/CHE indicator and SHA flow outputs are not both available.']);
        }

        $fundFlow = [];
        $heatmap = [];
        $trend = [];
        foreach ($rows as $row) {
            if ($row->value === null || blank($row->getAttribute('expenditure_type'))) {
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

        return new PolicyDashboardResult(true, null, $package, ['code' => $indicator->code, 'title' => $indicator->contract?->getAttribute('title') ?? $indicator->code, 'value' => $displayValue ?? $indicator->value, 'unit' => $indicator->unit, 'quality' => $indicator->getRawOriginal('quality_status'), 'target' => $target, 'status' => is_numeric($target) && is_numeric($displayValue) ? ((float) $displayValue <= (float) $target ? 'Within target' : 'Above target') : 'Not configured', 'lineage' => $indicator->lineage ?? [], 'limitations' => $indicator->limitations ?? []], $this->formatTree($fundFlow), $this->formatTree($heatmap), $this->formatTree($trend), is_array($package->getAttribute('limitations')) ? array_values($package->getAttribute('limitations')) : []);
    }

    private function add(?BigDecimal $current, BigDecimal $value): BigDecimal
    {
        return ($current ?? BigDecimal::zero())->plus($value);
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
