<?php
use App\Models\TabularPreparationRevision;
use App\Services\Processing\BuiltInPipelineService;
use App\Services\Processing\TabularPreparationService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    public ?int $versionId = null;
    public ?int $revisionId = null;
    #[Locked] public ?array $sample = null;
    public function mount(): void { abort_unless(auth()->user()->can('execute:tabular-preparation') || auth()->user()->can('manage:ingestion-pipelines'), 403); }
    #[Computed]
    public function inputs(): \Illuminate\Support\Collection { return app(BuiltInPipelineService::class)->inputs(auth()->user()); }
    #[Computed]
    public function revisions(): \Illuminate\Support\Collection { return app(TabularPreparationService::class)->revisions(auth()->user()); }
    #[Computed]
    public function newerInputs(): \Illuminate\Support\Collection {
        $selected = $this->inputs->firstWhere('id', $this->versionId);
        return $selected === null ? collect() : $this->inputs->filter(fn ($input) => $input->warehouse_dataset_edition_id === $selected->warehouse_dataset_edition_id && $input->version_number > $selected->version_number)->values();
    }
    #[Computed]
    public function successorRevisions(): \Illuminate\Support\Collection {
        $selected = $this->revisions->firstWhere('id', $this->revisionId);
        return $selected === null ? collect() : $this->revisions->filter(fn ($revision) => $revision->status === 'AVAILABLE' && ($revision->configuration['copied_from_revision_id'] ?? null) === $selected->id && $revision->warehouse_dataset_series_id === $selected->warehouse_dataset_series_id)->values();
    }
    public function updatedVersionId(): void { $this->sample = null; }
    public function updatedRevisionId(): void { $this->sample = null; }
    public function preview(TabularPreparationService $service): void {
        $this->validate(['versionId' => ['required', 'integer'], 'revisionId' => ['required', 'integer']]);
        $this->sample = null;
        $this->sample = $service->preview(auth()->user(), $this->versionId, TabularPreparationRevision::findOrFail($this->revisionId));
    }
    public function execute(TabularPreparationService $service): void {
        $this->validate(['versionId' => ['required', 'integer'], 'revisionId' => ['required', 'integer']]);
        $run = $service->execute(auth()->user(), $this->versionId, TabularPreparationRevision::findOrFail($this->revisionId));
        $this->redirectRoute('processing.tabular.show', ['run' => $run->id]);
    }
    public function rendering(): void {
        if ($this->sample !== null) {
            app(TabularPreparationService::class)->authorizePreview(auth()->user(), $this->versionId, TabularPreparationRevision::findOrFail($this->revisionId));
        }
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Tabular dataset preparation', 'url' => route('processing.tabular.index')], ['label' => 'Start a run']]" />
    <x-layout.page-header eyebrow="Data processing" title="Preview and execute" description="Choose an exact lake version and manager-declared revision. Preview never creates an admissible candidate." />
    @if ($errors->any())<x-ui.alert variant="danger" title="Preparation needs attention"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>@endif
    <x-ui.panel title="Pinned inputs">
        @if ($this->inputs->isEmpty() || $this->revisions->isEmpty())
            <x-ui.empty-state title="Preparation prerequisites unavailable" description="You need an authorized CSV version and an accessible configuration revision for its series." icon="sources" />
        @endif
        <form wire:submit="execute" class="space-y-4">
            <x-ui.select id="input-version" label="Exact lake version" wire:model.live="versionId" required>
                <option value="">Select a version</option>
                @foreach ($this->inputs as $input)<option value="{{ $input->id }}">{{ $input->edition->series->name }} · {{ $input->edition->coverage }} · v{{ $input->version_number }} (#{{ $input->id }})</option>@endforeach
            </x-ui.select>
            <x-ui.select id="revision" label="Configuration revision" wire:model.live="revisionId" required>
                <option value="">Select a revision for this series</option>
                @foreach ($this->revisions as $revision)<option value="{{ $revision->id }}">{{ $revision->name }} · #{{ $revision->id }} · {{ $revision->status }}</option>@endforeach
            </x-ui.select>
            <p class="text-sm text-muted">Drafts may be previewed by managers. Only available revisions can execute. Older authorized versions remain selectable; new versions never trigger automatic work.</p>
            @if ($this->newerInputs->isNotEmpty())
                <x-ui.alert variant="info" title="Newer input versions are available">This edition has newer authorized versions: {{ $this->newerInputs->map(fn ($input) => 'v'.$input->version_number.' (#'.$input->id.')')->join(', ') }}. Your selection has not changed.</x-ui.alert>
            @endif
            @if ($this->successorRevisions->isNotEmpty())
                <x-ui.alert variant="info" title="Newer configuration revisions are available">Available copies: {{ $this->successorRevisions->map(fn ($revision) => '#'.$revision->id)->join(', ') }}. Your selection has not changed.</x-ui.alert>
            @endif
            <div class="flex flex-wrap gap-3">
                <x-ui.button type="button" variant="secondary" wire:click="preview" wire:loading.attr="disabled">Preview sample</x-ui.button>
                @can('execute:tabular-preparation')<x-ui.button type="submit" wire:loading.attr="disabled">Execute background run</x-ui.button>@endcan
            </div>
            <p wire:loading role="status" class="text-sm text-muted">Checking selected input and configuration…</p>
        </form>
    </x-ui.panel>
    @if ($sample !== null)
        <x-ui.alert variant="info" title="Sample only — not validated or admissible">At most 100 included records are displayed after scanning at most 1,000. A sample cannot prove full validity or emptiness. {{ $sample['bound_reached'] ? 'The preview bound was reached.' : ($sample['scan_complete'] ? 'This sample scan reached the end of the input.' : 'This sample scan stopped before reaching the end of the input.') }}</x-ui.alert>
        <p class="text-sm text-muted">Source metadata assurance: {{ $sample['metadata_assurance'] }}. Scanned records: {{ $sample['scanned'] }}.</p>
        @if ($sample['structural_assurance'] === 'HEADERLESS_ACKNOWLEDGED')
            <x-ui.alert variant="warning" title="Headerless input">The manager acknowledged weaker structural assurance. Column positions and widths cannot detect reordered meanings.</x-ui.alert>
        @endif
        <details><summary class="cursor-pointer font-semibold focus-visible:outline focus-visible:outline-primary">Source column positions, original labels and excluded records</summary>
            <pre class="mt-3 overflow-x-auto whitespace-pre-wrap break-all text-xs">{{ json_encode(['source_columns' => $sample['source_columns'], 'excluded_records' => $sample['excluded_records']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
        </details>
        @include('pages.processing.tabular._findings', ['findings' => $sample['findings']])
        @if ($sample['findings_truncated'])<p class="text-sm text-warning">Detailed findings were truncated. Counts apply only to scanned records: {{ json_encode($sample['issue_counts']) }}</p>@endif
        @include('pages.processing.tabular._table', ['rows' => $sample['rows']])
    @endif
</div>
