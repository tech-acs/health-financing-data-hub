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

    public function chooseCurrent(): void
    {
        $this->exchange->selectCurrent(auth()->user(), $this->selected);
        $this->selectionMessage = 'Current warehouse version selected. Earlier versions remain available under their own access conditions.';
        unset($this->selected);
    }
};
?>

<div class="space-y-6">
    @php($dataset = $this->selected)
    @php($metadata = $dataset->metadata)
    <x-layout.breadcrumbs :items="[['label' => 'Data warehouse', 'url' => route('exchange.datasets.index')], ['label' => 'Dataset detail']]" />
    <x-layout.page-header eyebrow="Data warehouse" :title="$metadata['name']" description="Admitted warehouse version. Admission does not publish data publicly." />
    <x-ui.panel :title="$metadata['name']" :description="'Coverage: '.$metadata['coverage'].' · Edition version '.($dataset->version_number ?? '#'.$dataset->id).' · ID #'.$dataset->id">
        @if ($selectionMessage)<x-ui.alert variant="success" title="Current selection">{{ $selectionMessage }}</x-ui.alert>@endif
        <div class="flex flex-wrap items-center gap-3"><x-ui.badge variant="success">Admitted · {{ $metadata['quality']['status'] ?? 'PASSED' }}</x-ui.badge>@if ($dataset->is_current)<x-ui.badge variant="info">Current selection</x-ui.badge>@endif<span class="text-sm text-muted">Dataset key: {{ $metadata['dataset_key'] }} · Warehouse only · not publicly published</span></div>
        <p class="mt-3 text-sm text-muted">Admission does not establish fitness for a particular application.</p>
        @if ($this->impact['updated_inputs'])
            <x-ui.alert variant="warning" title="Updated inputs">Newer source versions are available (up to 25 shown): @foreach ($this->impact['newer_versions'] as $input){{ $input['source'] === 'exchange' ? 'Data warehouse' : 'Data lake' }} #{{ $input['version_id'] }}@if (! $loop->last), @endif @endforeach. This result has not changed. Choose compatible inputs and explicitly rerun its workflow; admission and current selection remain separate.</x-ui.alert>
        @else
            <p class="mt-3 text-sm text-muted">No newer accessible inputs are recorded for this result.</p>
        @endif
        @if ($this->currentVersion && ! $dataset->is_current)<p class="mt-2 text-sm text-muted">Selected current edition version: <a class="inline-flex min-h-10 items-center px-2 text-primary underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" href="{{ route('exchange.datasets.show', $this->currentVersion) }}">#{{ $this->currentVersion->id }}</a>. This earlier version remains accessible.</p>@endif
        @if (auth()->user()->can('manage:ingestion-pipelines') && ! $dataset->is_current)
            <div class="mt-3"><x-ui.button type="button" wire:click="chooseCurrent" wire:loading.attr="disabled" wire:target="chooseCurrent">Select as current</x-ui.button></div>
        @endif
        <div class="mt-4 flex flex-wrap gap-3"><x-ui.button variant="secondary" :href="route('exchange.datasets.index')">Back to catalogue</x-ui.button>@if ($this->canExport)<x-ui.button :href="route('exchange.datasets.export', $dataset)">Export CSV</x-ui.button>@if (($metadata['handoff']['kind'] ?? null) === 'hapt')<x-ui.button :href="route('exchange.datasets.hapt-export', $dataset)">Export HAPT handoff</x-ui.button>@endif @else <p class="self-center text-sm text-muted">Export is not permitted by your permissions or current source-use conditions.</p>@endif</div>
        @if (($metadata['handoff']['kind'] ?? null) === 'hapt')<x-ui.alert variant="warning" title="HAPT guide-based handoff">This package follows the public HAPT user guide. An authorized operator must confirm the study's import format, field bindings and results; HAPT acceptance has not been verified.</x-ui.alert>@endif
        <section class="mt-6" aria-label="Dataset fields"><h2 class="text-sm font-semibold text-foreground">Schema and meaning</h2><dl class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">@foreach ($metadata['fields'] as $field)
            <div class="rounded border border-border bg-surface-muted p-3"><dt class="font-semibold text-foreground">{{ $field['name'] }} <span class="font-normal text-muted">({{ $field['type'] }})</span></dt><dd class="mt-1 text-sm text-muted">{{ $field['meaning'] }} @if (filled($field['unit'] ?? null)) · Unit: {{ $field['unit'] }} @endif</dd></div>
        @endforeach</dl></section>
        <section class="mt-6" aria-label="Provenance and use conditions"><h2 class="text-sm font-semibold text-foreground">Provenance and access</h2><p class="mt-2 text-sm text-muted">Processing run #{{ $metadata['provenance']['run_id'] }} · {{ $metadata['provenance']['workflow'] }} v{{ $metadata['provenance']['workflow_version'] }}</p>
            @foreach ($metadata['access_conditions'] as $condition)<p class="mt-2 text-sm text-muted">Source grant #{{ $condition['grant_id'] }} · {{ $condition['terms'] }}</p>@endforeach
            @foreach ($metadata['provenance']['inputs'] as $name => $input)<p class="mt-2 break-all text-xs text-muted">{{ $name }}: {{ ($input['source'] ?? 'warehouse') === 'exchange' ? 'Data warehouse' : 'Data lake' }} version #{{ $input['version_id'] }} · SHA-256 {{ $input['checksum'] }}</p>@endforeach
            @if (isset($metadata['provenance']['configuration_version']))<p class="mt-2 break-all text-xs text-muted">Configuration version: {{ $metadata['provenance']['configuration_version'] }} · Mapping: {{ json_encode($metadata['provenance']['configuration']) }}</p>@endif
            @forelse ($metadata['quality']['findings'] ?? [] as $finding)<p class="mt-2 text-sm text-muted">{{ $finding }}</p>@empty <p class="mt-2 text-sm text-muted">No additional findings recorded.</p>@endforelse
        </section>
    </x-ui.panel>
    <x-ui.panel title="Version-specific field relationships" description="Optional documentation of linked fields. A relationship never runs a join; configure and explicitly execute a processing workflow to combine data.">
        <x-ui.button variant="secondary" :href="route('exchange.datasets.relationships.index', $dataset)">View relationships</x-ui.button>
    </x-ui.panel>
    <x-ui.panel title="Contents" description="Browse the admitted records, 25 rows per page.">
        <div wire:loading><x-ui.skeleton class="h-24 w-full" /></div>
        @foreach ($this->preview as $row)
            <dl class="mb-3 grid gap-3 rounded border border-border p-3 sm:grid-cols-2 lg:grid-cols-3" wire:key="exchange-row-{{ $dataset->id }}-{{ $loop->index }}">
                @foreach ($metadata['fields'] as $field)
                    @php($value = $row['data'][$field['name']])
                    <div class="min-w-0"><dt class="text-xs font-semibold text-muted">{{ $field['name'] }}</dt><dd class="whitespace-pre-wrap break-words text-sm text-foreground">{{ $value === null ? 'Missing ('.($row['source_states'][$field['name']] ?? 'unknown').')' : (is_bool($value) ? ($value ? 'true' : 'false') : $value) }}</dd></div>
                @endforeach
                <div class="min-w-0 sm:col-span-2 lg:col-span-3"><dt class="text-xs font-semibold text-muted">Source row lineage</dt><dd class="break-all text-xs text-foreground">{{ json_encode($row['lineage']) }}</dd></div>
            </dl>
        @endforeach
        <div class="mt-4 flex flex-wrap items-center gap-3">
            <x-ui.button type="button" variant="secondary" wire:click="changePreviewPage({{ $previewPage - 1 }})" :disabled="$previewPage <= 1">Previous</x-ui.button>
            <span class="text-sm text-muted">Page {{ $previewPage }} of {{ max(1, (int) ceil(count($dataset->records) / 25)) }}</span>
            <x-ui.button type="button" variant="secondary" wire:click="changePreviewPage({{ $previewPage + 1 }})" :disabled="$previewPage >= ceil(count($dataset->records) / 25)">Next</x-ui.button>
        </div>
    </x-ui.panel>
</div>
