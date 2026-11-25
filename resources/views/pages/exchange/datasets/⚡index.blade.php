<?php

use App\Models\ExchangeDataset;
use App\Services\Exchange\ExchangeDatasetService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public ?int $datasetId = null;

    public string $search = '';

    public string $sort = 'newest';

    public string $reviewDatasetKey = '';

    public bool $requiresReview = true;

    public ?string $reviewMessage = null;
    public ?string $selectionMessage = null;

    public ?int $relatedDatasetId = null;
    public string $leftField = '';
    public string $rightField = '';
    public string $relationshipDescription = '';
    public ?string $relationshipMessage = null;

    private ExchangeDatasetService $exchange;

    public function boot(ExchangeDatasetService $exchange): void
    {
        $this->exchange = $exchange;
    }

    public function mount(?int $dataset = null): void
    {
        $this->datasetId = $dataset;
    }

    #[Computed]
    public function reviewRequirements(): \Illuminate\Support\Collection
    {
        return $this->exchange->reviewRequirements(auth()->user());
    }

    public function saveReviewRequirement(): void
    {
        $this->exchange->requireReview(auth()->user(), $this->reviewDatasetKey, $this->requiresReview);
        $this->reviewMessage = 'Dataset admission requirement saved. Existing output decisions remain associated with their runs.';
        unset($this->reviewRequirements);
    }

    public function saveRelationship(): void
    {
        $this->exchange->relate(auth()->user(), $this->selected, $this->leftField,
            ExchangeDataset::findOrFail($this->relatedDatasetId), $this->rightField, $this->relationshipDescription);
        $this->relationshipMessage = 'Relationship recorded. No processing or join was started.';
        unset($this->relationships);
    }

    public function chooseCurrent(): void
    {
        $this->exchange->selectCurrent(auth()->user(), $this->selected);
        $this->selectionMessage = 'Current warehouse version selected. Earlier versions remain available under their own access conditions.';
        unset($this->selected);
    }

    #[Computed]
    public function impact(): array
    {
        return $this->selected ? $this->exchange->impact(auth()->user(), $this->selected) : [];
    }

    #[Computed]
    public function currentVersion(): ?ExchangeDataset
    {
        return $this->selected ? $this->exchange->current(auth()->user(), $this->selected) : null;
    }

    #[Computed]
    public function relationships(): \Illuminate\Support\Collection
    {
        return $this->selected ? $this->exchange->relationships(auth()->user(), $this->selected) : collect();
    }

    #[Computed]
    public function datasets(): \Illuminate\Support\Collection
    {
        return $this->exchange->catalogue(auth()->user())
            ->filter(fn (ExchangeDataset $dataset): bool => $this->search === '' || str_contains(mb_strtolower($dataset->metadata['name'].' '.$dataset->metadata['coverage']), mb_strtolower(trim($this->search))))
            ->when($this->sort === 'oldest', fn ($datasets) => $datasets->reverse())
            ->values();
    }

    #[Computed]
    public function selected(): ?ExchangeDataset
    {
        return $this->datasetId === null ? null : $this->exchange->detail(auth()->user(), ExchangeDataset::findOrFail($this->datasetId));
    }

    #[Computed]
    public function preview(): array
    {
        return $this->selected ? $this->exchange->preview(auth()->user(), $this->selected, $this->previewPage) : [];
    }

    public int $previewPage = 1;

    public function changePreviewPage(int $page): void
    {
        $pages = max(1, (int) ceil(count($this->selected?->records ?? []) / 25));
        $this->previewPage = max(1, min($page, $pages));
        unset($this->preview);
    }

    #[Computed]
    public function canExport(): bool
    {
        return $this->selected !== null && $this->exchange->canExport(auth()->user(), $this->selected);
    }

    public function render(): mixed
    {
        return $this->view();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data warehouse', 'url' => route('exchange.datasets.index')], ['label' => $this->selected ? 'Dataset detail' : 'Catalogue']]" />
    <x-layout.page-header eyebrow="Data warehouse" title="Dataset catalogue" description="Discover governed processed datasets. Admission makes data available here, not publicly published." />
    @if (auth()->user()->can('approve:review'))<div><x-ui.button variant="secondary" :href="route('exchange.reviews.index')">Admission review queue</x-ui.button></div>@endif
    @if (auth()->user()->can('manage:ingestion-pipelines') && $datasetId === null)
        <x-ui.panel title="Dataset admission governance" description="Require a separate reviewer for a stable dataset key, independently of workflow execution and public access. The rule applies to future outputs from every workflow bound to that key, even if its display name changes.">
            @if ($reviewMessage)<x-ui.alert variant="success" title="Governance saved">{{ $reviewMessage }}</x-ui.alert>@endif
            @if ($errors->any())<x-ui.alert variant="danger" title="Requirement needs attention">{{ implode(' ', $errors->all()) }}</x-ui.alert>@endif
            <form wire:submit="saveReviewRequirement" class="mt-4 grid items-end gap-4 sm:grid-cols-2">
                <x-ui.input id="exchange-review-key" label="Dataset key in the admission contract" wire:model="reviewDatasetKey" required hint="Stable identifier shared by all workflows producing versions of this dataset (letters, numbers, dashes or underscores)." />
                <x-ui.checkbox id="exchange-review-required" label="Require separate admission review" wire:model="requiresReview" />
                <div class="sm:col-span-2"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="saveReviewRequirement">Save admission requirement</x-ui.button></div>
            </form>
            @if ($this->reviewRequirements->isEmpty())<x-ui.empty-state title="No dataset rules yet" description="Save a requirement for a dataset before its next output is submitted." icon="sources" />
            @else <ul class="mt-4 space-y-2 text-sm text-muted">@foreach ($this->reviewRequirements as $requirement)<li wire:key="exchange-requirement-{{ $requirement->id }}">{{ $requirement->dataset_key }} · {{ $requirement->requires_review ? 'Review required' : 'Direct admission allowed when the workflow permits it' }}</li>@endforeach</ul>@endif
        </x-ui.panel>
    @endif
    @if ($this->selected)
        @php($dataset = $this->selected)
        @php($metadata = $dataset->metadata)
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
            <div class="mt-4 flex flex-wrap gap-3"><x-ui.button variant="secondary" :href="route('exchange.datasets.index')">Back to catalogue</x-ui.button>@if ($this->canExport)<x-ui.button :href="route('exchange.datasets.export', $dataset)">Export CSV</x-ui.button>@else <p class="self-center text-sm text-muted">Export is not permitted by your permissions or current source-use conditions.</p>@endif</div>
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
            @if ($relationshipMessage)<x-ui.alert variant="success" title="Relationship saved">{{ $relationshipMessage }}</x-ui.alert>@endif
            @if ($errors->any())<x-ui.alert variant="danger" title="Relationship needs attention">{{ implode(' ', $errors->all()) }}</x-ui.alert>@endif
            @if ($this->relationships->isEmpty())<x-ui.empty-state title="No relationships" description="No field relationships have been recorded for this version." icon="sources" />
            @else <ul class="space-y-2 text-sm text-muted">@foreach ($this->relationships as $relationship)<li wire:key="relationship-{{ $relationship->id }}">Warehouse #{{ $relationship->left_dataset_id }} · {{ $relationship->left_field }} → Warehouse #{{ $relationship->right_dataset_id }} · {{ $relationship->right_field }} — {{ $relationship->description }}</li>@endforeach</ul>@endif
            @if (auth()->user()->can('manage:ingestion-pipelines'))
                <form wire:submit="saveRelationship" class="mt-4 grid gap-4 sm:grid-cols-2">
                    <x-ui.select id="relationship-left" label="Field in this version" wire:model="leftField" required><option value="">Select a field</option>@foreach ($metadata['fields'] as $field)<option value="{{ $field['name'] }}">{{ $field['name'] }}</option>@endforeach</x-ui.select>
                    <x-ui.select id="relationship-version" label="Related warehouse version" wire:model.live="relatedDatasetId" required><option value="">Select a version</option>@foreach ($this->datasets as $candidate)<option value="{{ $candidate->id }}">#{{ $candidate->id }} · {{ $candidate->metadata['name'] }}</option>@endforeach</x-ui.select>
                    <x-ui.input id="relationship-right" label="Field in related version" wire:model="rightField" required hint="Use an exact field name in the selected version." />
                    <x-ui.input id="relationship-description" label="Relationship description" wire:model="relationshipDescription" required />
                    <div class="sm:col-span-2"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="saveRelationship">Record relationship</x-ui.button></div>
                </form>
            @endif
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
    @else
        <x-ui.panel title="Admitted datasets" description="Only datasets allowed by your current permissions and source-use grants appear here.">
            <div wire:loading><x-ui.skeleton class="h-24 w-full" /></div>
            <div class="mb-4 flex flex-wrap items-end gap-3"><x-data.search-input placeholder="Search accessible datasets" wire:model.live.debounce.300ms="search" /><x-ui.select id="exchange-sort" label="Order" wire:model.live="sort"><option value="newest">Newest first</option><option value="oldest">Oldest first</option></x-ui.select></div>
            @if ($this->datasets->isEmpty())<x-ui.empty-state title="No matching datasets" description="No admitted datasets match your search and current source-use access. Ask a steward about processing and grants." icon="sources" />
            @else <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">@foreach ($this->datasets as $dataset)<a href="{{ route('exchange.datasets.show', $dataset) }}" wire:navigate wire:key="exchange-{{ $dataset->id }}" class="block rounded border border-border bg-surface p-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"><span class="font-semibold text-foreground">{{ $dataset->metadata['name'] }}</span><span class="mt-2 block text-sm text-muted">{{ $dataset->metadata['coverage'] }} · Version {{ $dataset->version_number ?? '#'.$dataset->id }} · Admitted @if ($dataset->is_current) · Current @endif</span></a>@endforeach</div>@endif
        </x-ui.panel>
    @endif
</div>
