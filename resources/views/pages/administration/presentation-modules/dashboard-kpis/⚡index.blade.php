<?php

declare(strict_types=1);

use App\Enums\PresentationModule;
use App\Models\PresentationDashboardKpi;
use App\Models\PresentationModuleFeature;
use App\Models\ReleasePackageItem;
use App\Services\PolicyDashboardService;
use App\Services\PresentationEvidenceService;
use App\Services\PresentationModuleService;
use Livewire\Component;

new class extends Component
{
    public ?int $featuredIndicatorId = null;

    public array $selectedDashboardKpiIds = [];

    public array $dashboardKpiConfigurations = [];

    public ?string $message = null;

    private PolicyDashboardService $dashboardService;

    private PresentationEvidenceService $evidenceService;

    private PresentationModuleService $moduleService;

    public function boot(PolicyDashboardService $dashboardService, PresentationEvidenceService $evidenceService, PresentationModuleService $moduleService): void
    {
        $this->dashboardService = $dashboardService;
        $this->evidenceService = $evidenceService;
        $this->moduleService = $moduleService;
    }

    public function mount(): void
    {
        $setting = $this->moduleService->setting(PresentationModule::ExecutivePolicyDashboard);
        $this->featuredIndicatorId = $setting->featured_indicator_id;

        foreach ($this->dashboardIndicators as $entry) {
            $indicatorId = $entry['indicator']->id;
            $this->dashboardKpiConfigurations[$indicatorId] = ['package_id' => $entry['package_id']];
        }

        $dashboardPackageId = PresentationModuleFeature::query()
            ->where('module', PresentationModule::ExecutivePolicyDashboard)
            ->orderBy('position')
            ->value('statistical_release_package_id');
        foreach (PresentationDashboardKpi::query()->where('statistical_release_package_id', $dashboardPackageId)->orderBy('position')->get() as $kpi) {
            $this->selectedDashboardKpiIds[] = (string) $kpi->derived_indicator_id;
            $this->dashboardKpiConfigurations[$kpi->derived_indicator_id] = [
                'package_id' => $kpi->statistical_release_package_id,
                'position' => $kpi->position,
                'editorial_label' => $kpi->editorial_label,
                'editorial_explanation' => $kpi->editorial_explanation,
                'target' => $kpi->target,
                'warning_threshold' => $kpi->warning_threshold,
                'target_scope' => $kpi->target_scope,
            ];
        }
    }

    public function save(): void
    {
        $this->authorize('manage:presentation-modules');
        $this->validate([
            'featuredIndicatorId' => ['nullable', 'integer'],
            'selectedDashboardKpiIds' => ['array'],
            'selectedDashboardKpiIds.*' => ['integer', 'distinct'],
            'dashboardKpiConfigurations' => ['array'],
        ]);

        $configurations = collect($this->selectedDashboardKpiIds)->values()->map(function (int|string $indicatorId, int $position): array {
            $configuration = $this->dashboardKpiConfigurations[(int) $indicatorId] ?? $this->dashboardKpiConfigurations[(string) $indicatorId] ?? [];

            return [...$configuration, 'indicator_id' => (int) $indicatorId, 'position' => (int) ($configuration['position'] ?? $position)];
        })->all();

        $this->evidenceService->setFeaturedIndicator(auth()->user(), $this->featuredIndicatorId);
        $this->dashboardService->saveDashboardKpis(auth()->user(), $configurations);
        $this->message = 'Executive dashboard KPI settings saved.';
    }

    public function render(): mixed
    {
        $this->authorize('manage:presentation-modules');

        return $this->view();
    }

    #[Livewire\Attributes\Computed]
    public function dashboardIndicators(): array
    {
        $packageId = PresentationModuleFeature::query()
            ->where('module', PresentationModule::ExecutivePolicyDashboard)
            ->orderBy('position')
            ->value('statistical_release_package_id');

        return ReleasePackageItem::query()
            ->with('derivedIndicator.contract')
            ->where('statistical_release_package_id', $packageId)
            ->where('output_type', 'derived_indicator')
            ->get()
            ->filter(fn (ReleasePackageItem $item): bool => $item->derivedIndicator !== null)
            ->unique('derived_indicator_id')
            ->map(fn (ReleasePackageItem $item): array => ['indicator' => $item->derivedIndicator, 'package_id' => $item->statistical_release_package_id])
            ->values()
            ->all();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Presentation & exports'], ['label' => 'Executive dashboard KPIs']]" />
    <x-layout.page-header eyebrow="System" title="Executive dashboard KPIs" description="Select and order released indicators, then add editorial context and target thresholds without changing approved values.">
    </x-layout.page-header>
    @if ($message)<x-ui.alert variant="success" title="Settings saved">{{ $message }}</x-ui.alert>@endif
    <x-ui.panel title="Executive dashboard KPIs" description="Select and order released indicators, then add editorial context and target thresholds without changing approved values.">
        <form id="dashboard-kpis-form" wire:submit="save" class="space-y-5">
            <x-ui.select label="Initial KPI fallback" wire:model="featuredIndicatorId"><option value="">Use the first curated KPI</option>@foreach ($this->dashboardIndicators as $entry)<option value="{{ $entry['indicator']->id }}">{{ $entry['indicator']->contract?->title ?? $entry['indicator']->code }}</option>@endforeach</x-ui.select>
            @foreach ($this->dashboardIndicators as $entry)
                @php($indicator = $entry['indicator'])
                <fieldset class="rounded-md border border-border p-4"><legend class="sr-only">{{ $indicator->code }} dashboard KPI</legend><x-ui.checkbox label="{{ $indicator->contract?->title ?? $indicator->code }} ({{ $indicator->period }})" value="{{ $indicator->id }}" wire:model="selectedDashboardKpiIds" /><div class="mt-4 grid gap-4 sm:grid-cols-2"><x-ui.input label="Editorial label" wire:model="dashboardKpiConfigurations.{{ $indicator->id }}.editorial_label" /><x-ui.input label="Position" type="number" min="0" wire:model="dashboardKpiConfigurations.{{ $indicator->id }}.position" /><x-ui.input label="Target" type="number" step="any" wire:model="dashboardKpiConfigurations.{{ $indicator->id }}.target" /><x-ui.input label="Warning threshold" type="number" step="any" wire:model="dashboardKpiConfigurations.{{ $indicator->id }}.warning_threshold" /><x-ui.select label="Target scope" wire:model="dashboardKpiConfigurations.{{ $indicator->id }}.target_scope"><option value="">Select scope</option><option value="national">National</option><option value="international">International</option></x-ui.select></div><x-ui.textarea class="mt-4" label="Editorial explanation" wire:model="dashboardKpiConfigurations.{{ $indicator->id }}.editorial_explanation" /></fieldset>
            @endforeach
            <div class="flex justify-end pt-5"><x-ui.button type="submit">Save dashboard KPIs</x-ui.button></div>
        </form>
    </x-ui.panel>
</div>
