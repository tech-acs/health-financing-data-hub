<?php

use App\Models\SourceSubmission;
use App\Models\SourceIngestionPipeline;
use App\Services\Warehouse\WarehouseCollectionService;
use Livewire\Attributes\Computed;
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
        $version = $this->pipelineId === null
            ? $warehouse->collectOriginal(auth()->user(), $attributes, $this->file)
            : $warehouse->collectWithPipeline(auth()->user(), SourceIngestionPipeline::findOrFail($this->pipelineId), $attributes, $this->file);

        $this->redirectRoute('warehouse.datasets.show', $version);
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data lake', 'url' => route('warehouse.datasets.index')], ['label' => 'Collect source']]" />
    <x-layout.page-header eyebrow="Data lake" title="Collect a source" description="Preserve original CSV, JSON or XLSX data without preparing its contents. Only you can inspect this collection." />
    @if ($errors->any())
        <x-ui.alert variant="danger" title="Collection needs attention">
            <ul class="list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </x-ui.alert>
    @endif
    <x-ui.panel title="Source details">
        <form wire:submit="save" class="space-y-4">
            @can('viewAny', SourceIngestionPipeline::class)
                <x-ui.select id="lake-pipeline" label="Collection pipeline (optional)" wire:model.live="pipelineId">
                    <option value="">Upload an original file</option>
                    @foreach ($this->pipelines as $pipeline)
                        <option value="{{ $pipeline->id }}">{{ $pipeline->name }} — {{ $pipeline->dataSource->name }}</option>
                    @endforeach
                </x-ui.select>
                <p class="text-sm text-muted">Configure collection pipelines in <a class="text-primary underline" href="{{ route('administration.ingestion-pipelines') }}">ingestion pipeline administration</a>. Acquisition pipelines retrieve their own source; file pipelines require an upload. Collection checks allowed formats but does not apply parser mappings to the original data.</p>
            @endcan
            @if ($pipelineId === null)
                <x-ui.input id="lake-source-name" label="Source name" wire:model="sourceName" required />
            @endif
            <div class="grid gap-4 sm:grid-cols-2"><x-ui.input id="lake-series" label="Dataset name" wire:model="seriesName" required /><x-ui.input id="lake-coverage" label="Coverage" wire:model="coverage" required /></div>
            <x-ui.input id="lake-provenance" label="Provenance URL (optional)" type="url" wire:model="provenanceUri" />
            <x-ui.input id="lake-file" label="Source file (for upload pipelines)" type="file" wire:model="file" />
            <p wire:loading wire:target="file" class="text-sm text-muted">Uploading file...</p>
            <p wire:loading wire:target="save" class="text-sm text-muted" role="status">Collecting source data...</p>
            <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="file,save">Collect source</x-ui.button>
        </form>
    </x-ui.panel>
</div>
