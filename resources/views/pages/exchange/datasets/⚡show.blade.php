<?php

use App\Models\ExchangeDataset;
use App\Services\Exchange\ExchangeDatasetService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public int $datasetId;
    public int $previewPage = 1;
    public ?string $selectionMessage = null;
    public bool $showTechnicalDetails = false;

    private ExchangeDatasetService $exchange;

    public function boot(ExchangeDatasetService $exchange): void
    {
        $this->exchange = $exchange;
    }

    public function mount(int $dataset): void
    {
        $this->datasetId = $dataset;
    }

    #[Computed]
    public function selected(): ExchangeDataset
    {
        return $this->exchange->detail(auth()->user(), ExchangeDataset::findOrFail($this->datasetId));
    }

    #[Computed]
    public function impact(): array
    {
        return $this->exchange->impact(auth()->user(), $this->selected);
    }

    #[Computed]
    public function currentVersion(): ?ExchangeDataset
    {
        return $this->exchange->current(auth()->user(), $this->selected);
    }

    #[Computed]
    public function preview(): array
    {
        return $this->exchange->preview(auth()->user(), $this->selected, $this->previewPage);
    }

    #[Computed]
    public function canExport(): bool
    {
        return $this->exchange->canExport(auth()->user(), $this->selected);
    }

    public function changePreviewPage(int $page): void
    {
        $pages = max(1, (int) ceil(count($this->selected->records ?? []) / 25));
        $this->previewPage = max(1, min($page, $pages));
        unset($this->preview);
    }

    public function openTechnicalDetails(): void
    {
        $this->showTechnicalDetails = true;
    }

    public function closeTechnicalDetails(): void
    {
        $this->showTechnicalDetails = false;
        $this->dispatch('technical-details-closed', target: 'dataset-technical-details-trigger');
    }

    public function chooseCurrent(): void
    {
        $this->exchange->selectCurrent(auth()->user(), $this->selected);
        $this->selectionMessage = 'Current warehouse version selected. Earlier versions remain available under their own access conditions.';
        unset($this->selected);
    }
};
?>

<div class="space-y-6" x-on:technical-details-closed.window="$nextTick(() => document.getElementById($event.detail.target)?.focus())">
    @php($dataset = $this->selected)
    @php($metadata = $dataset->metadata)
    <x-layout.breadcrumbs :items="[['label' => 'Data warehouse', 'url' => route('exchange.datasets.index')], ['label' => 'Dataset detail']]" />
    <x-layout.page-header eyebrow="Data warehouse" :title="$metadata['name']" description="Admitted warehouse version. Admission does not publish data publicly or establish fitness for a particular application." />
    <x-ui.panel :title="$metadata['name']" :description="'Coverage: '.$metadata['coverage'].' · Edition version '.($dataset->version_number ?? '#'.$dataset->id).' · ID #'.$dataset->id">
        @if ($selectionMessage)<x-ui.alert variant="success" title="Current selection">{{ $selectionMessage }}</x-ui.alert>@endif
        <div class="flex flex-wrap items-center gap-3"><x-ui.badge :variant="($metadata['quality']['status'] ?? 'PASSED') === 'WARNING' ? 'warning' : 'success'">Admitted · {{ $metadata['quality']['status'] ?? 'PASSED' }}</x-ui.badge>@if ($dataset->is_current)<x-ui.badge variant="info">Current selection</x-ui.badge>@endif<span class="text-sm text-muted">Dataset key: {{ $metadata['dataset_key'] }} · Warehouse only · not publicly published</span></div>
        <nav aria-label="Dataset actions" class="mt-4 flex flex-wrap items-center gap-2 lg:flex-nowrap lg:overflow-x-auto">
            <x-ui.button variant="secondary" class="shrink-0" :href="route('exchange.datasets.relationships.index', $dataset)">View relationships</x-ui.button>
            @if ($this->canExport)
                <x-ui.button variant="secondary" class="shrink-0" :navigate="false" :href="route('exchange.datasets.export', $dataset)">Export CSV</x-ui.button>
                @if (($metadata['handoff']['kind'] ?? null) === 'hapt')
                    <x-ui.button variant="secondary" class="shrink-0" :navigate="false" :href="route('exchange.datasets.hapt-export', $dataset)">Export HAPT handoff</x-ui.button>
                @endif
            @endif
            @if (auth()->user()->can('manage:ingestion-pipelines') && ! $dataset->is_current)
                <x-ui.button type="button" class="shrink-0 lg:ml-auto" wire:click="chooseCurrent" wire:loading.attr="disabled" wire:target="chooseCurrent">Select as current</x-ui.button>
            @endif
        </nav>
        @if (! $this->canExport)<p class="mt-2 text-sm text-muted">Export is not permitted by your permissions or current source-use conditions.</p>@endif
        @if ($this->impact['updated_inputs'])
            <x-ui.alert variant="warning" title="Updated inputs">Newer source versions are available (up to 25 shown): @foreach ($this->impact['newer_versions'] as $input){{ $input['source'] === 'exchange' ? 'Data warehouse' : 'Data lake' }} #{{ $input['version_id'] }}@if (! $loop->last), @endif @endforeach. This result has not changed. Choose compatible inputs and explicitly rerun its workflow; admission and current selection remain separate.</x-ui.alert>
        @else
            <p class="mt-3 text-sm text-muted">No newer accessible inputs are recorded for this result.</p>
        @endif
        @if ($this->currentVersion && ! $dataset->is_current)<p class="mt-2 text-sm text-muted">Selected current edition version: <a class="inline-flex min-h-10 items-center px-2 text-primary underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" href="{{ route('exchange.datasets.show', $this->currentVersion) }}">#{{ $this->currentVersion->id }}</a>. This earlier version remains accessible.</p>@endif
        @if (($metadata['handoff']['kind'] ?? null) === 'hapt')<x-ui.alert variant="warning" title="HAPT guide-based handoff">This package follows the public HAPT user guide. An authorized operator must confirm the study's import format, field bindings and results; HAPT acceptance has not been verified.</x-ui.alert>@endif
        <section class="mt-6" aria-label="Dataset fields"><h2 class="text-sm font-semibold text-foreground">Schema and meaning</h2><dl class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">@foreach ($metadata['fields'] as $field)
            <div class="rounded border border-border bg-surface-muted p-3"><dt class="font-semibold text-foreground">{{ $field['name'] }} <span class="font-normal text-muted">({{ $field['type'] }})</span></dt><dd class="mt-1 text-sm text-muted">{{ $field['meaning'] }} @if (filled($field['unit'] ?? null)) · Unit: {{ $field['unit'] }} @endif</dd></div>
        @endforeach</dl></section>
        <section class="mt-6" aria-label="Provenance and use conditions"><h2 class="text-sm font-semibold text-foreground">Provenance and access</h2><p class="mt-2 text-sm text-muted">Processing run #{{ $metadata['provenance']['run_id'] }} · {{ $metadata['provenance']['workflow'] }} v{{ $metadata['provenance']['workflow_version'] }}</p>
            @foreach ($metadata['access_conditions'] as $condition)<p class="mt-2 text-sm text-muted">Source grant #{{ $condition['grant_id'] }} · {{ $condition['terms'] }}</p>@endforeach
            @foreach ($metadata['provenance']['inputs'] as $name => $input)<p class="mt-2 text-sm text-muted">{{ $name }}: {{ ($input['source'] ?? 'warehouse') === 'exchange' ? 'Data warehouse' : 'Data lake' }} version #{{ $input['version_id'] }}</p>@endforeach
            @foreach ($metadata['quality']['checks'] ?? [] as $check)<p class="mt-2 text-sm text-muted">{{ $check }}</p>@endforeach
            @forelse ($metadata['quality']['findings'] ?? [] as $finding)<p class="mt-2 text-sm text-muted">{{ $finding }}</p>@empty <p class="mt-2 text-sm text-muted">No additional findings recorded.</p>@endforelse
            <div class="mt-4"><x-ui.button id="dataset-technical-details-trigger" type="button" size="compact" variant="secondary" aria-haspopup="dialog" wire:click="openTechnicalDetails" wire:loading.attr="disabled" wire:target="openTechnicalDetails">View technical details</x-ui.button></div>
        </section>
    </x-ui.panel>
    <x-ui.panel title="Contents" description="Browse the admitted records, 25 rows per page.">
        <div wire:loading><x-ui.skeleton class="h-24 w-full" /></div>
        <p class="mb-3 text-sm text-muted">Source order and configured field order are preserved. Scroll horizontally for wide tables. Missing values are labelled and distinct from zero.</p>
        @include('pages.processing.tabular._table', ['rows' => $this->preview, 'columns' => array_column($metadata['fields'], 'name'), 'rowOffset' => ($previewPage - 1) * 25])
        <div class="mt-4 flex flex-wrap items-center gap-3">
            <x-ui.button type="button" variant="secondary" wire:click="changePreviewPage({{ $previewPage - 1 }})" :disabled="$previewPage <= 1">Previous</x-ui.button>
            <span class="text-sm text-muted">Page {{ $previewPage }} of {{ max(1, (int) ceil(count($dataset->records) / 25)) }}</span>
            <x-ui.button type="button" variant="secondary" wire:click="changePreviewPage({{ $previewPage + 1 }})" :disabled="$previewPage >= ceil(count($dataset->records) / 25)">Next</x-ui.button>
        </div>
    </x-ui.panel>
    @if ($showTechnicalDetails)
        <x-ui.modal id="dataset-technical-details-title" title="Dataset technical details" description="Read-only source identity and processing record." size="3xl" :focus-trap="true" close-action="closeTechnicalDetails">
            <div class="space-y-5">
                @foreach ($metadata['provenance']['inputs'] as $name => $input)
                    <div><h3 class="text-sm font-semibold text-foreground">{{ $name }} · SHA-256</h3><p class="mt-1 break-all font-mono text-xs text-muted">{{ $input['checksum'] }}</p></div>
                @endforeach
                @if (isset($metadata['provenance']['configuration_version']))
                    <div><h3 class="text-sm font-semibold text-foreground">Configuration version</h3><p class="mt-1 break-all font-mono text-xs text-muted">{{ $metadata['provenance']['configuration_version'] }}</p></div>
                @endif
                @if (isset($metadata['provenance']['configuration']))
                    <div><h3 class="text-sm font-semibold text-foreground">Run configuration</h3><pre class="mt-2 max-h-64 overflow-auto rounded-md border border-border bg-surface-muted p-3 text-xs text-foreground">{{ json_encode($metadata['provenance']['configuration'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre></div>
                @endif
                @if (isset($metadata['provenance']['runtime']))
                    <div><h3 class="text-sm font-semibold text-foreground">Runtime and scan</h3><pre class="mt-2 max-h-64 overflow-auto rounded-md border border-border bg-surface-muted p-3 text-xs text-foreground">{{ json_encode(['runtime' => $metadata['provenance']['runtime'], 'statistics' => $metadata['provenance']['statistics'] ?? null], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre></div>
                @endif
            </div>
        </x-ui.modal>
    @endif
</div>
