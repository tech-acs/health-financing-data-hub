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
    public string $fieldDescriptions = '';
    public ?int $pipelineId = null;
    #[Locked]
    public ?int $corrects = null;

    public function mount(?int $corrects = null): void
    {
        $this->corrects = $corrects ?? (request()->integer('corrects') ?: null);
        if ($this->corrects !== null) {
            $correction = $this->correction();
            $this->fieldDescriptions = json_encode($correction->pipeline_manifest['field_descriptions'] ?? [], JSON_THROW_ON_ERROR);
        }
    }

    #[Computed]
    public function correction(): ?WarehouseDatasetVersion
    {
        if ($this->corrects === null) {
            return null;
        }
        $version = app(WarehouseCollectionService::class)->view(auth()->user(), WarehouseDatasetVersion::findOrFail($this->corrects));
        abort_unless(app(WarehouseCollectionService::class)->canCollectCorrection(auth()->user(), $version), 403);

        return $version;
    }

    #[Computed]
    public function correctionPipeline(): ?SourceIngestionPipeline
    {
        $correction = $this->correction;
        if ($correction === null || $correction->source_ingestion_pipeline_id === null) {
            return null;
        }
        return SourceIngestionPipeline::query()->with('steps')
            ->where('data_source_id', $correction->edition->series->data_source_id)
            ->where('status', 'ACTIVE')->latest('id')->first();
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
        $correction = $this->correction;
        if ($correction?->source_authorization_grant_id !== null) {
            $descriptions = json_decode($this->fieldDescriptions, true);
            if (! is_array($descriptions) || ! array_is_list($descriptions)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['fieldDescriptions' => 'Enter a JSON list of field descriptions.']);
            }
            $version = $warehouse->collectGrantCorrection(auth()->user(), $correction, $this->file, $this->provenanceUri ?: null, $descriptions);
        } else {
            $version = $correction !== null
                ? ($correction->source_ingestion_pipeline_id === null
                    ? $warehouse->collectOriginal(auth()->user(), $attributes, $this->file, correction: $correction)
                    : $warehouse->collectWithPipeline(auth()->user(), $this->correctionPipeline ?? throw \Illuminate\Validation\ValidationException::withMessages(['pipelineId' => 'This source has no active collection pipeline.']), $attributes, $this->file, $correction))
                : ($this->pipelineId === null
                    ? $warehouse->collectOriginal(auth()->user(), $attributes, $this->file)
                    : $warehouse->collectWithPipeline(auth()->user(), SourceIngestionPipeline::findOrFail($this->pipelineId), $attributes, $this->file));
        }

        $this->redirectRoute('warehouse.datasets.show', $version);
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data lake', 'url' => route('warehouse.datasets.index')], ['label' => 'Collect source']]" />
    <x-layout.page-header eyebrow="Data lake" :title="$this->correction ? 'Collect a correction' : 'Collect a source'" description="Preserve original CSV, JSON or XLSX data without preparing its contents. Access follows the source authorization." />
    <p class="text-sm text-muted">Runtime-assembled ingestion pipelines collect source material. Built-in processing pipelines are separate and run explicitly on a collected lake version.</p>
    @if ($errors->any())
        <x-ui.alert variant="danger" title="Collection needs attention">
            <ul class="list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </x-ui.alert>
    @endif
    <x-ui.panel title="Source details">
        <form wire:submit="save" class="space-y-4">
            @if ($this->correction)
                <p class="text-sm text-muted">New version of {{ $this->correction->edition->series->name }} · {{ $this->correction->edition->coverage }}. Earlier versions and processing results remain unchanged. Preparation must be run explicitly.</p>
                @if ($this->correction->source_ingestion_pipeline_id)
                    <p class="text-sm text-muted">Collection uses the assigned pipeline; connector pipelines retrieve their own source.</p>
                @endif
                @if ($this->correction->source_authorization_grant_id)
                    <x-ui.textarea id="correction-fields" label="Field descriptions (JSON list)" wire:model="fieldDescriptions" hint="Update descriptions if the corrected source columns have changed." />
                @endif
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
            @if (! in_array($this->correctionPipeline?->steps->first()?->adapter_key, ['api_pull', 'sftp_pickup'], true))
                <x-ui.input id="lake-file" label="Source file (for upload pipelines)" type="file" wire:model="file" />
            @endif
            <p wire:loading wire:target="file" class="text-sm text-muted">Uploading file...</p>
            <p wire:loading wire:target="save" class="text-sm text-muted" role="status">Collecting source data...</p>
            <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="file,save">Collect source</x-ui.button>
        </form>
    </x-ui.panel>
</div>
