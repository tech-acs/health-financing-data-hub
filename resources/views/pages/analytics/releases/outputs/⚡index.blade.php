<?php

declare(strict_types=1);

use App\Models\StatisticalReleasePackage;
use App\Services\ReleaseOutputService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public string $view = 'working';

    private ReleaseOutputService $releaseOutputService;

    public function mount(): void
    {
        $this->view = in_array((string) request()->route('releaseOutputView'), ['published', 'review', 'working', 'history'], true) ? (string) request()->route('releaseOutputView') : 'working';
    }

    public function boot(ReleaseOutputService $releaseOutputService): void
    {
        $this->releaseOutputService = $releaseOutputService;
    }

    public function export()
    {
        return $this->releaseOutputService->export(auth()->user());
    }

    #[Computed]
    public function package(): ?StatisticalReleasePackage
    {
        return $this->view === 'history' ? null : $this->releaseOutputService->packageFor(auth()->user(), $this->view);
    }

    #[Computed]
    public function history(): array
    {
        return $this->view === 'history' ? $this->releaseOutputService->history(auth()->user()) : [];
    }

    public function render(): mixed
    {
        return $this->view();
    }
};
?>

<div class="space-y-6">
    @php
        $breadcrumbLabels = ['published' => 'Published', 'review' => 'Under review', 'working' => 'Drafts', 'history' => 'History'];
    @endphp
    <x-layout.breadcrumbs :items="[['label' => 'Analytics & Publication'], ['label' => 'Publication'], ['label' => 'Release outputs'], ['label' => $breadcrumbLabels[$view] ?? 'Published']]" />
    <x-layout.page-header eyebrow="Analytics & Publication" title="Release outputs" description="Inspect draft, review, published, and historical outputs from governed statistical release packages.">
        <x-slot name="actions">@if ($view === 'published' && $this->package)<x-ui.button wire:click="export" wire:loading.attr="disabled" variant="secondary">Export approved package</x-ui.button>@endif</x-slot>
    </x-layout.page-header>
    <x-ui.tabs aria-label="Release output views">
        <x-ui.tab id="release-output-tab-published" aria-controls="release-output-panel-published" :href="route('workspace.release-outputs.view', ['releaseOutputView' => 'published'])" wire:navigate :active="$view === 'published'">Published</x-ui.tab>
        <x-ui.tab id="release-output-tab-review" aria-controls="release-output-panel-review" :href="route('workspace.release-outputs.view', ['releaseOutputView' => 'review'])" wire:navigate :active="$view === 'review'">Under review</x-ui.tab>
        <x-ui.tab id="release-output-tab-working" aria-controls="release-output-panel-working" :href="route('workspace.release-outputs.view', ['releaseOutputView' => 'working'])" wire:navigate :active="$view === 'working'">Drafts</x-ui.tab>
        <x-ui.tab id="release-output-tab-history" aria-controls="release-output-panel-history" :href="route('workspace.release-outputs.view', ['releaseOutputView' => 'history'])" wire:navigate :active="$view === 'history'">History</x-ui.tab>
    </x-ui.tabs>
    <div id="release-output-panel-{{ $view }}" role="tabpanel" aria-labelledby="release-output-tab-{{ $view }}">
    @if ($view === 'history')
        <x-ui.panel title="Release history" description="Superseded and withdrawn releases remain visible to authorized users but are not current evidence."><x-data.table><table class="min-w-full text-left text-sm"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Version</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Period</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Scope</th></tr></thead><tbody class="divide-y divide-border">@if (empty($this->history))<x-data.empty-row :colspan="4" title="No superseded or withdrawn releases" description="Superseded and withdrawn statistical releases will remain visible here for audit." icon="releases" />@else @foreach ($this->history as $historic)<tr><td class="px-5 py-4 font-medium text-foreground">{{ $historic->version }}</td><td class="px-5 py-4 text-muted">{{ $historic->reference_period }}</td><td class="px-5 py-4"><x-ui.badge variant="neutral">{{ $historic->status->value }}</x-ui.badge></td><td class="px-5 py-4 text-muted">{{ $historic->scope['geography'] ?? 'N/A' }}</td></tr>@endforeach @endif</tbody></table></x-data.table></x-ui.panel>
    @elseif ($this->package)
        @php
            $packageTitle = match ($view) {
                'published' => 'Published release package',
                'review' => 'Release package under review',
                default => 'Draft release package',
            };
        @endphp
        <x-ui.panel :title="$packageTitle" description="The outputs represented by this statistical release package."><div class="flex items-start justify-between gap-4"><div><p class="text-sm font-semibold text-foreground">{{ $this->package->version }}</p><p class="mt-1 text-sm text-muted">Period {{ $this->package->reference_period }} / {{ $this->package->scope['geography'] ?? 'N/A' }} / {{ $this->package->status->value }}</p></div><x-ui.badge variant="{{ $view === 'published' ? 'success' : ($view === 'review' ? 'warning' : 'neutral') }}">Package identity: {{ $this->package->package_id }}</x-ui.badge></div><div class="mt-4 grid gap-3 md:grid-cols-3"><x-data.metric-card label="Included outputs" :value="$this->package->items->count()" /><x-data.metric-card label="Data quality" :value="$this->package->quality_assessment['status'] ?? 'PENDING'" /><x-data.metric-card label="Partial scope" :value="$this->package->is_partial ? 'Yes' : 'No'" /></div></x-ui.panel>
        <x-ui.panel title="Indicators" description="Values retain type, limitations, source period, and lineage."><x-data.table><table class="min-w-full text-left text-sm"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Indicator</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Value</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Type / quality</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Lineage</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->package->items->filter(fn ($item): bool => $item->derivedIndicator !== null) as $item)<tr><td class="px-5 py-4 font-medium text-foreground">{{ $item->derivedIndicator->code }}<span class="block text-xs text-muted">{{ $item->derivedIndicator->result_version }}</span></td><td class="px-5 py-4 font-semibold text-foreground">{{ $item->derivedIndicator->display_value }} {{ $item->derivedIndicator->unit }}</td><td class="px-5 py-4 text-muted">{{ $item->derivedIndicator->data_type }} / {{ $item->derivedIndicator->quality_status->value }}</td><td class="px-5 py-4 text-xs text-muted">{{ count($item->derivedIndicator->dependency_manifest) }} pinned dependencies</td></tr>@empty<x-data.empty-row :colspan="4" title="No indicators in this package" description="The package manifest does not include derived indicator outputs." icon="indicators" />@endforelse</tbody></table></x-data.table></x-ui.panel>
    @else
        @php
            $emptyState = match ($view) {
                'published' => ['title' => 'Current published package', 'description' => 'The approved package currently supplying published release outputs.', 'empty_title' => 'No current published package', 'empty_description' => 'Approve a statistical release package to make it available here.', 'icon' => 'releases'],
                'review' => ['title' => 'Packages under review', 'description' => 'Release packages awaiting governance review.', 'empty_title' => 'No packages under review', 'empty_description' => 'Packages submitted for review will appear here.', 'icon' => 'review'],
                default => ['title' => 'Draft packages', 'description' => 'Release packages being prepared for submission or review.', 'empty_title' => 'No draft packages', 'empty_description' => 'Assemble a statistical release package to start a draft.', 'icon' => 'releases'],
            };
        @endphp
        <x-ui.panel :title="$emptyState['title']" :description="$emptyState['description']">
            <x-ui.empty-state :title="$emptyState['empty_title']" :description="$emptyState['empty_description']" :icon="$emptyState['icon']" />
        </x-ui.panel>
    @endif
    </div>
</div>
