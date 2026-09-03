<?php

declare(strict_types=1);

use App\Enums\PresentationAccessLevel;
use App\Enums\PresentationModule;
use App\Models\PresentationModuleFeature;
use App\Models\PresentationIndicatorFeature;
use App\Models\PresentationDashboardKpi;
use App\Models\DerivedIndicator;
use App\Models\ReleasePackageItem;
use App\Services\PresentationEvidenceService;
use App\Services\PresentationModuleService;
use App\Services\PolicyDashboardService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public array $accessLevels = [];

    public array $enabled = [];

    public array $matrixViews = [];

    public array $selectedPackageIds = [];

    public array $selectedIndicatorIds = [];

    public ?int $featuredIndicatorId = null;

    public array $selectedDashboardKpiIds = [];

    public array $dashboardKpiConfigurations = [];

    public ?string $message = null;

    private PresentationModuleService $moduleService;

    private PresentationEvidenceService $evidenceService;

    private PolicyDashboardService $dashboardService;

    public function boot(PresentationModuleService $moduleService, PresentationEvidenceService $evidenceService, PolicyDashboardService $dashboardService): void
    {
        $this->moduleService = $moduleService;
        $this->evidenceService = $evidenceService;
        $this->dashboardService = $dashboardService;
    }

    public function mount(): void
    {
        foreach ($this->moduleService->navigation() as $module) {
            $this->accessLevels[$module['module']] = $module['access_level'];
            $this->enabled[$module['module']] = $module['enabled'];
        }
        foreach ($this->moduleService->definitions() as $module => $definition) {
            $setting = $this->moduleService->setting($module);
            $this->accessLevels[$module] = $setting->getRawOriginal('access_level');
            $this->enabled[$module] = $setting->enabled;
            if ($module === PresentationModule::MatrixTables->value) {
                $this->matrixViews = $this->moduleService->matrixViews();
            }
            $this->selectedPackageIds[$module] = PresentationModuleFeature::query()
                ->where('module', $module)
                ->orderBy('position')
                ->pluck('statistical_release_package_id')
                ->map(fn (int $id): string => (string) $id)
                ->all();
            if ($module === PresentationModule::ExecutivePolicyDashboard->value) {
                $this->featuredIndicatorId = $setting->featured_indicator_id;
            }
        }
        foreach ($this->eligiblePackages as $package) {
            $this->selectedIndicatorIds[$package->id] = PresentationIndicatorFeature::query()->where('statistical_release_package_id', $package->id)->pluck('derived_indicator_id')->map(fn (int $id): string => (string) $id)->all();
        }
        foreach ($this->dashboardIndicators as $entry) {
            $indicatorId = $entry['indicator']->id;
            $this->dashboardKpiConfigurations[$indicatorId] = ['package_id' => $entry['package_id'], ...($this->dashboardKpiConfigurations[$indicatorId] ?? [])];
        }
        $dashboardPackageId = PresentationModuleFeature::query()->where('module', PresentationModule::ExecutivePolicyDashboard)->orderBy('position')->value('statistical_release_package_id');
        foreach (PresentationDashboardKpi::query()->where('statistical_release_package_id', $dashboardPackageId)->orderBy('position')->get() as $kpi) {
            $this->selectedDashboardKpiIds[] = (string) $kpi->derived_indicator_id;
            $this->dashboardKpiConfigurations[$kpi->derived_indicator_id] = ['package_id' => $kpi->statistical_release_package_id, 'position' => $kpi->position, 'editorial_label' => $kpi->editorial_label, 'editorial_explanation' => $kpi->editorial_explanation, 'target' => $kpi->target, 'warning_threshold' => $kpi->warning_threshold, 'target_scope' => $kpi->target_scope];
        }
    }

    public function save(): void
    {
        $this->authorize('manage presentation modules');
        $this->validate([
            'accessLevels' => ['array'],
            'accessLevels.*' => ['required', 'string', 'in:public,authenticated'],
            'enabled' => ['array'],
            'enabled.*' => ['boolean'],
            'matrixViews' => ['array'],
            'matrixViews.*' => ['boolean'],
            'selectedPackageIds' => ['array'],
            'selectedPackageIds.*' => ['array'],
            'selectedPackageIds.*.*' => ['integer'],
            'selectedIndicatorIds' => ['array'],
            'selectedIndicatorIds.*' => ['array'],
            'selectedIndicatorIds.*.*' => ['integer'],
            'featuredIndicatorId' => ['nullable', 'integer'],
            'selectedDashboardKpiIds' => ['array'],
            'selectedDashboardKpiIds.*' => ['integer', 'distinct'],
            'dashboardKpiConfigurations' => ['array'],
        ]);

        $changes = [];
        foreach ($this->moduleService->definitions() as $module => $definition) {
            $changes[$module] = ['enabled' => (bool) ($this->enabled[$module] ?? false), 'access_level' => $this->accessLevels[$module] ?? PresentationAccessLevel::Public->value];
            if ($module === PresentationModule::MatrixTables->value) {
                $changes[$module]['matrix_views'] = $this->matrixViews;
            }
        }
        $selections = collect($this->selectedPackageIds)->map(fn (array $packageIds): array => array_map('intval', $packageIds))->all();
        $indicatorSelections = collect($this->selectedIndicatorIds)->map(fn (array $indicatorIds): array => array_map('intval', $indicatorIds))->all();
        $this->evidenceService->save(auth()->user(), $changes, $selections, $indicatorSelections);
        $this->evidenceService->setFeaturedIndicator(auth()->user(), $this->featuredIndicatorId);
        $configurations = collect($this->selectedDashboardKpiIds)->values()->map(function (int|string $indicatorId, int $position): array {
            $configuration = $this->dashboardKpiConfigurations[(int) $indicatorId] ?? $this->dashboardKpiConfigurations[(string) $indicatorId] ?? [];
            return [...$configuration, 'indicator_id' => (int) $indicatorId, 'position' => (int) ($configuration['position'] ?? $position)];
        })->all();
        $this->dashboardService->saveDashboardKpis(auth()->user(), $configurations);
        $this->message = 'Presentation module access saved.';
    }

    #[Computed]
    public function definitions(): array
    {
        return $this->moduleService->definitions();
    }

    #[Computed]
    public function eligiblePackages(): array
    {
        return $this->evidenceService->eligiblePackages()->all();
    }

    #[Computed]
    public function dashboardIndicators(): array
    {
        $packageId = PresentationModuleFeature::query()->where('module', PresentationModule::ExecutivePolicyDashboard)->orderBy('position')->value('statistical_release_package_id');
        return ReleasePackageItem::query()->with('derivedIndicator.contract')->where('statistical_release_package_id', $packageId)->where('output_type', 'derived_indicator')->get()->filter(fn (ReleasePackageItem $item): bool => $item->derivedIndicator !== null)->unique('derived_indicator_id')->map(fn (ReleasePackageItem $item): array => ['indicator' => $item->derivedIndicator, 'package_id' => $item->statistical_release_package_id])->values()->all();
    }

    public function render(): mixed
    {
        $this->authorize('manage presentation modules');

        return $this->view();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Presentation & dissemination'], ['label' => 'Module access']]" />
    <x-layout.page-header eyebrow="System" title="Presentation & dissemination" description="Control which Last Mile modules are available and who may access them.">
        <x-slot name="actions"><x-ui.button type="submit" form="presentation-module-form"><x-ui.icon name="save" size="4" /> Save access settings</x-ui.button></x-slot>
    </x-layout.page-header>
    @if ($message)<x-ui.alert variant="success" title="Settings saved">{{ $message }}</x-ui.alert>@endif
    <x-ui.panel title="Last Mile modules" description="Modules are enabled for guests by default. Change a module to authenticated when its published evidence requires a signed-in, permissioned audience.">
        <form id="presentation-module-form" wire:submit="save" class="divide-y divide-border">
            @foreach ($this->definitions as $module => $definition)
                <fieldset class="grid gap-4 py-5 first:pt-0 last:pb-0 lg:grid-cols-[minmax(0,1fr)_12rem_12rem] lg:items-center">
                    <legend class="sr-only">{{ $definition['label'] }}</legend>
                    <div><h2 class="text-sm font-semibold text-foreground">{{ $definition['label'] }}</h2><p class="mt-1 max-w-2xl text-sm leading-6 text-muted">{{ $definition['description'] }}</p><p class="mt-2 text-xs text-muted">View permission: <span class="font-mono text-primary-strong">{{ $definition['permission'] }}</span></p></div>
                    <x-ui.checkbox label="Enabled" wire:model="enabled.{{ $module }}" />
                    <x-ui.select id="access-level-{{ $module }}" label="Audience" wire:model="accessLevels.{{ $module }}">
                        <option value="public">Guest / public</option>
                        <option value="authenticated">Authenticated users</option>
                    </x-ui.select>
                    @if ($module === PresentationModule::MatrixTables->value)
                        <div class="lg:col-span-3"><p class="text-sm font-medium text-foreground">Available matrix views</p><p class="mt-1 text-xs text-muted">Choose which standard SHA cross-tabulations users can open.</p><div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4"><x-ui.checkbox label="HC by HP" wire:model="matrixViews.hc_hp" /><x-ui.checkbox label="HP by HF" wire:model="matrixViews.hp_hf" /><x-ui.checkbox label="HC by HF" wire:model="matrixViews.hc_hf" /><x-ui.checkbox label="FS by HF (scheme revenue)" wire:model="matrixViews.fs_hf" /></div></div>
                    @endif
                </fieldset>
            @endforeach
        </form>
    </x-ui.panel>
    <x-ui.panel title="Featured release packages" description="Only approved, current packages from the configured country are available. A package can be featured in more than one module.">
        <div class="space-y-6">
            @forelse ($this->eligiblePackages as $package)
                <div class="rounded-md border border-border p-4">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 class="text-sm font-semibold text-foreground">{{ $package->version }}</h2>
                        <span class="text-xs text-muted">{{ $package->reference_period }} · {{ $package->scope['geography'] ?? 'national' }}</span>
                    </div>
                    <div class="mt-4 grid gap-3 sm:grid-cols-2">
                        @foreach ($this->definitions as $module => $definition)
                            <x-ui.checkbox label="{{ $definition['label'] }}" value="{{ $package->id }}" wire:model="selectedPackageIds.{{ $module }}" />
                        @endforeach
                    </div>
                    @php($packageIndicators = $package->items->where('output_type', 'derived_indicator')->pluck('derivedIndicator')->filter())
                    @if ($packageIndicators->isNotEmpty())
                        <div class="mt-4 border-t border-border pt-4"><p class="text-xs font-semibold uppercase tracking-wider text-muted">Discoverable indicators</p><div class="mt-3 grid gap-3 sm:grid-cols-2">@foreach ($packageIndicators as $indicator)<x-ui.checkbox label="{{ $indicator->contract?->title ?? $indicator->code }}" value="{{ $indicator->id }}" wire:model="selectedIndicatorIds.{{ $package->id }}" />@endforeach</div></div>
                    @endif
                </div>
            @empty
                <x-ui.empty-state title="No eligible release packages" description="Approve and mark a statistical release package current before featuring it." icon="releases" />
            @endforelse
        </div>
    </x-ui.panel>
    <x-ui.panel title="Executive dashboard KPIs" description="Select and order released indicators, then add editorial context and target thresholds without changing approved values.">
        <div class="space-y-5">
            <x-ui.select label="Initial KPI fallback" wire:model="featuredIndicatorId"><option value="">Use the first curated KPI</option>@foreach ($this->dashboardIndicators as $entry)<option value="{{ $entry['indicator']->id }}">{{ $entry['indicator']->contract?->title ?? $entry['indicator']->code }}</option>@endforeach</x-ui.select>
            @foreach ($this->dashboardIndicators as $entry)
                @php($indicator = $entry['indicator'])
                <fieldset class="rounded-md border border-border p-4"><legend class="sr-only">{{ $indicator->code }} dashboard KPI</legend><x-ui.checkbox label="{{ $indicator->contract?->title ?? $indicator->code }} ({{ $indicator->period }})" value="{{ $indicator->id }}" wire:model="selectedDashboardKpiIds" /><div class="mt-4 grid gap-4 sm:grid-cols-2"><x-ui.input label="Editorial label" wire:model="dashboardKpiConfigurations.{{ $indicator->id }}.editorial_label" /><x-ui.input label="Position" type="number" min="0" wire:model="dashboardKpiConfigurations.{{ $indicator->id }}.position" /><x-ui.input label="Target" type="number" step="any" wire:model="dashboardKpiConfigurations.{{ $indicator->id }}.target" /><x-ui.input label="Warning threshold" type="number" step="any" wire:model="dashboardKpiConfigurations.{{ $indicator->id }}.warning_threshold" /><x-ui.select label="Target scope" wire:model="dashboardKpiConfigurations.{{ $indicator->id }}.target_scope"><option value="">Select scope</option><option value="national">National</option><option value="international">International</option></x-ui.select></div><x-ui.textarea class="mt-4" label="Editorial explanation" wire:model="dashboardKpiConfigurations.{{ $indicator->id }}.editorial_explanation" /></fieldset>
            @endforeach
        </div>
    </x-ui.panel>
    <x-ui.alert variant="info" title="Governance boundary">Changing access does not alter approved health financing evidence. Every presentation route and download applies the same access decision, country scope, release eligibility, and disclosure rules.</x-ui.alert>
</div>
