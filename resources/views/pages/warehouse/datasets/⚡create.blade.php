<?php

use App\Models\SourceSubmission;
use App\Models\SourceIngestionPipeline;
use App\Models\WarehouseDatasetVersion;
use App\Services\Warehouse\WarehouseCollectionService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use WithFileUploads;

    public $file = null;
    public string $sourceName = '';
    public string $seriesName = '';
    public string $coverage = '';
    public string $provenanceUri = '';
    public ?int $pipelineId = null;
    #[Locked]
    public ?int $corrects = null;

    public function mount(?int $corrects = null): void
    {
        $this->corrects = $corrects ?? (request()->integer('corrects') ?: null);
        if ($this->corrects !== null) {
            $this->correction();
        }
    }

    #[Computed]
    public function correction(): ?WarehouseDatasetVersion
    {
        if ($this->corrects === null) {
            return null;
        }
        $version = app(WarehouseCollectionService::class)->view(auth()->user(), WarehouseDatasetVersion::findOrFail($this->corrects));
        abort_unless($version->source_authorization_grant_id === null && $version->source_ingestion_pipeline_id === null && $version->collected_by_user_id === auth()->id(), 403);

        return $version;
    }

    #[Computed]
    public function pipelines(): \Illuminate\Support\Collection
    {
        if (! auth()->user()->can('viewAny', SourceIngestionPipeline::class)) {
            return collect();
        }

        return SourceIngestionPipeline::query()->where('country_code', auth()->user()->country_code)
            ->where('status', 'ACTIVE')->with('dataSource')->orderBy('name')->get();
    }

    public function save(WarehouseCollectionService $warehouse): void
    {
        $this->authorize('create', SourceSubmission::class);
        $attributes = [
            'source_name' => $this->sourceName, 'series_name' => $this->seriesName,
            'coverage' => $this->coverage, 'provenance_uri' => $this->provenanceUri ?: null,
        ];
        $version = $this->corrects !== null
            ? $warehouse->collectOriginal(auth()->user(), $attributes, $this->file, correction: $this->correction)
            : ($this->pipelineId === null
            ? $warehouse->collectOriginal(auth()->user(), $attributes, $this->file)
            : $warehouse->collectWithPipeline(auth()->user(), SourceIngestionPipeline::findOrFail($this->pipelineId), $attributes, $this->file));

        $this->redirectRoute('warehouse.datasets.show', $version);
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data lake', 'url' => route('warehouse.datasets.index')], ['label' => 'Collect source']]" />
    <x-layout.page-header eyebrow="Data lake" :title="$this->correction ? 'Collect a correction' : 'Collect a source'" description="Preserve original CSV, JSON or XLSX data without preparing its contents. Only you can inspect this collection." />
    @if ($errors->any())
        <x-ui.alert variant="danger" title="Collection needs attention">
            <ul class="list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </x-ui.alert>
    @endif
    <x-ui.panel title="Source details">
        <form wire:submit="save" class="space-y-4">
            @if ($this->correction)
                <p class="text-sm text-muted">New version of {{ $this->correction->edition->series->name }} · {{ $this->correction->edition->coverage }}. Earlier versions and processing results remain unchanged. Preparation must be run explicitly.</p>
            @else
            @can('viewAny', SourceIngestionPipeline::class)
                <x-ui.select id="lake-pipeline" label="Collection pipeline (optional)" wire:model.live="pipelineId">
                    <option value="">Upload an original file</option>
                    @foreach ($this->pipelines as $pipeline)
                        <option value="{{ $pipeline->id }}">{{ $pipeline->name }} — {{ $pipeline->dataSource->name }}</option>
                    @endforeach
                </x-ui.select>
                <p class="text-sm text-muted">Configure collection pipelines in <a class="text-primary underline" href="{{ route('administration.ingestion-pipelines') }}">ingestion pipeline administration</a>. Acquisition pipelines retrieve their own source; file pipelines require an upload. Parser settings affect the preview, not the preserved original.</p>
            @endcan
            @if ($pipelineId === null)
                <x-ui.input id="lake-source-name" label="Source name" wire:model="sourceName" required />
            @endif
            <div class="grid gap-4 sm:grid-cols-2"><x-ui.input id="lake-series" label="Dataset name" wire:model="seriesName" required /><x-ui.input id="lake-coverage" label="Coverage" wire:model="coverage" required /></div>
            @endif
            <x-ui.input id="lake-provenance" label="Provenance URL (optional)" type="url" wire:model="provenanceUri" />
            <x-ui.input id="lake-file" label="Source file (for upload pipelines)" type="file" wire:model="file" />
            <p wire:loading wire:target="file" class="text-sm text-muted">Uploading file...</p>
            <p wire:loading wire:target="save" class="text-sm text-muted" role="status">Collecting source data...</p>
            <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="file,save">Collect source</x-ui.button>
        </form>
    </x-ui.panel>
</div>
