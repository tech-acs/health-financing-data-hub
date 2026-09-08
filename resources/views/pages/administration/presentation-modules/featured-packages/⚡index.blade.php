<?php

declare(strict_types=1);

use App\Models\PresentationIndicatorFeature;
use App\Models\PresentationModuleFeature;
use App\Services\PresentationEvidenceService;
use App\Services\PresentationModuleService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public array $selectedPackageIds = [];

    public array $selectedIndicatorIds = [];

    public ?string $message = null;

    private PresentationEvidenceService $evidenceService;

    private PresentationModuleService $moduleService;

    public function boot(PresentationEvidenceService $evidenceService, PresentationModuleService $moduleService): void
    {
        $this->evidenceService = $evidenceService;
        $this->moduleService = $moduleService;
    }

    public function mount(): void
    {
        foreach ($this->moduleService->definitions() as $module => $definition) {
            $this->selectedPackageIds[$module] = PresentationModuleFeature::query()
                ->where('module', $module)
                ->orderBy('position')
                ->pluck('statistical_release_package_id')
                ->map(fn (int $id): string => (string) $id)
                ->all();
        }

        foreach ($this->eligiblePackages as $package) {
            $this->selectedIndicatorIds[$package->id] = PresentationIndicatorFeature::query()
                ->where('statistical_release_package_id', $package->id)
                ->pluck('derived_indicator_id')
                ->map(fn (int $id): string => (string) $id)
                ->all();
        }
    }

    public function save(): void
    {
        $this->authorize('manage:presentation-modules');
        $this->validate([
            'selectedPackageIds' => ['array'],
            'selectedPackageIds.*' => ['array'],
            'selectedPackageIds.*.*' => ['integer'],
            'selectedIndicatorIds' => ['array'],
            'selectedIndicatorIds.*' => ['array'],
            'selectedIndicatorIds.*.*' => ['integer'],
        ]);

        foreach ($this->moduleService->definitions() as $module => $definition) {
            $setting = $this->moduleService->setting($module);
            $packageIds = $setting->enabled ? array_map('intval', $this->selectedPackageIds[$module] ?? []) : [];
            $this->evidenceService->feature(auth()->user(), $module, $packageIds);
        }

        $indicatorSelections = collect($this->selectedIndicatorIds)
            ->map(fn (array $indicatorIds): array => array_map('intval', $indicatorIds))
            ->all();
        $this->evidenceService->featureIndicators(auth()->user(), $indicatorSelections);
        $this->message = 'Featured release package settings saved.';
    }

    public function render(): mixed
    {
        $this->authorize('manage:presentation-modules');

        return $this->view();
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
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Presentation & exports'], ['label' => 'Featured release packages']]" />
    <x-layout.page-header eyebrow="System" title="Featured release packages" description="Choose which approved release packages and indicators are available through each presentation module.">
    </x-layout.page-header>
    @if ($message)<x-ui.alert variant="success" title="Settings saved">{{ $message }}</x-ui.alert>@endif
    <x-ui.panel title="Featured release packages" description="Only approved, current packages from the configured country are available. A package can be featured in more than one module.">
        <form id="featured-packages-form" wire:submit="save" class="space-y-6">
            @forelse ($this->eligiblePackages as $package)
                <div class="rounded-md border border-border p-4">
                    <div class="flex flex-wrap items-baseline justify-between gap-2"><h2 class="text-sm font-semibold text-foreground">{{ $package->version }}</h2><span class="text-xs text-muted">{{ $package->reference_period }} · {{ $package->scope['geography'] ?? 'national' }}</span></div>
                    <div class="mt-4 grid gap-3 sm:grid-cols-2">@foreach ($this->definitions as $module => $definition)<x-ui.checkbox label="{{ $definition['label'] }}" value="{{ $package->id }}" wire:model="selectedPackageIds.{{ $module }}" />@endforeach</div>
                    @php($packageIndicators = $package->items->where('output_type', 'derived_indicator')->pluck('derivedIndicator')->filter())
                    @if ($packageIndicators->isNotEmpty())
                        <div class="mt-4 border-t border-border pt-4"><p class="text-xs font-semibold uppercase tracking-wider text-muted">Discoverable indicators</p><div class="mt-3 grid gap-3 sm:grid-cols-2">@foreach ($packageIndicators as $indicator)<x-ui.checkbox label="{{ $indicator->contract?->title ?? $indicator->code }}" value="{{ $indicator->id }}" wire:model="selectedIndicatorIds.{{ $package->id }}" />@endforeach</div></div>
                    @endif
                </div>
            @empty
                <x-ui.empty-state title="No eligible release packages" description="Approve and mark a statistical release package current before featuring it." icon="releases" />
            @endforelse
            <div class="flex justify-end pt-5"><x-ui.button type="submit">Save featured packages</x-ui.button></div>
        </form>
    </x-ui.panel>
</div>
