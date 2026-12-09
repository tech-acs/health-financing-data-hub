<?php

use App\Enums\SourceIngestionPipelineStatus;
use App\Models\SourceSubmission;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use WithFileUploads;

    public $file = null;
    public ?int $grantId = null;
    public ?int $pipelineId = null;
    public string $seriesName = '';
    public string $coverage = '';
    public string $concept = '';
    public string $period = '';
    public string $geography = '';
    public string $provenanceUri = '';
    public string $fieldDescriptions = '';

    public function mount(): void
    {
        $corrects = request()->integer('corrects');
        if ($corrects > 0) {
            $this->redirectRoute('warehouse.datasets.correction', ['corrects' => $corrects]);
        }
    }

    #[Computed]
    public function grants(): \Illuminate\Support\Collection
    {
        return app(WarehouseCollectionService::class)->availableGrants(auth()->user());
    }

    #[Computed]
    public function selectedGrant(): ?\App\Models\SourceAuthorizationGrant
    {
        return $this->grants->firstWhere('id', $this->grantId);
    }

    #[Computed]
    public function pipelines(): \Illuminate\Support\Collection
    {
        return $this->selectedGrant?->dataSource?->ingestionPipelines
            ->where('status', SourceIngestionPipelineStatus::Active)->values() ?? collect();
    }

    public function updatedGrantId(): void
    {
        $this->reset('pipelineId', 'concept', 'period', 'geography', 'file');
    }

    public function updatedPipelineId(): void
    {
        $this->reset('file');
    }

    public function save(WarehouseCollectionService $warehouse): void
    {
        $this->authorize('create', SourceSubmission::class);
        $this->validate(['grantId' => ['required', 'integer'], 'pipelineId' => ['required', 'integer']]);
        $descriptions = $this->fieldDescriptions === '' ? [] : json_decode($this->fieldDescriptions, true);
        if (! is_array($descriptions) || ! array_is_list($descriptions)) {
            throw ValidationException::withMessages(['fieldDescriptions' => 'Enter a JSON list of field descriptions.']);
        }

        $version = $warehouse->collect(auth()->user(), [
            'grant_id' => $this->grantId, 'pipeline_id' => $this->pipelineId,
            'series_name' => $this->seriesName, 'coverage' => $this->coverage,
            'concept' => $this->concept, 'period' => $this->period, 'geography' => $this->geography,
            'provenance_uri' => $this->provenanceUri ?: null, 'field_descriptions' => $descriptions,
        ], $this->file);

        if (! $version->wasRecentlyCreated) {
            session()->flash('collection_outcome', 'No new source data was found. The existing dataset version was reused.');
        }
        $this->redirectRoute('warehouse.datasets.show', $version);
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data lake', 'url' => route('warehouse.datasets.index')], ['label' => 'Collect source']]" />
    <x-layout.page-header eyebrow="Data lake" title="Collect a source" description="Select an authorized source and its collection pipeline." />
    @if ($errors->any())
        <x-ui.alert variant="danger" title="Collection needs attention"><ul class="list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>
    @endif
    <x-ui.panel title="Collection details">
        @if ($this->grants->isEmpty())
            <x-ui.empty-state title="No assigned sources" description="Ask a source manager for an active grant and collection pipeline." icon="sources" />
        @else
            <form wire:submit="save" class="space-y-4">
                <x-ui.select id="lake-source" label="Source" wire:model.live="grantId" required>
                    <option value="">Select a source</option>
                    @foreach ($this->grants as $grant)<option value="{{ $grant->id }}">{{ $grant->dataSource?->name }} · {{ $grant->name }}</option>@endforeach
                </x-ui.select>
                @if ($this->selectedGrant)
                    <x-ui.select id="lake-pipeline" label="Collection pipeline" wire:model.live="pipelineId" required>
                        <option value="">Select a pipeline</option>
                        @foreach ($this->pipelines as $pipeline)<option value="{{ $pipeline->id }}">{{ $pipeline->name }} · {{ $pipeline->version }}</option>@endforeach
                    </x-ui.select>
                    @if ($this->pipelines->isEmpty())<p class="text-sm text-muted">This source has no active collection pipeline. Ask a source manager to configure one.</p>@endif
                @endif
                 @if ($this->pipelines->firstWhere('id', $pipelineId))
                     @php($pipeline = $this->pipelines->firstWhere('id', $pipelineId))
                     @if (in_array($pipeline->steps->first()?->adapter_key, ['api_pull', 'sftp_pickup'], true))
                         <x-ui.alert variant="info" title="Acquisition pipeline">Run this pipeline from source intake to declare its period type, vintage, extraction time, and provenance before pulling data. The result will appear here in the data lake.</x-ui.alert>
                         <x-ui.button :href="route('workspace.sources.create')" variant="secondary">Go to source intake</x-ui.button>
                     @else
                     <div class="grid gap-4 sm:grid-cols-2"><x-ui.input id="lake-series" label="Dataset name" wire:model="seriesName" required /><x-ui.input id="lake-coverage" label="Coverage" wire:model="coverage" required /></div>
                    @if (! $this->selectedGrant->source_wide)
                    <div class="grid gap-4 sm:grid-cols-3">
                        <x-ui.select id="lake-concept" label="Authorized concept" wire:model="concept" required><option value="">Select concept</option>@foreach ($this->selectedGrant->concepts as $item)<option value="{{ $item }}">{{ $item }}</option>@endforeach</x-ui.select>
                        <x-ui.select id="lake-period" label="Authorized period" wire:model="period" required><option value="">Select period</option>@foreach ($this->selectedGrant->periods as $item)<option value="{{ $item }}">{{ $item }}</option>@endforeach</x-ui.select>
                        <x-ui.select id="lake-geography" label="Authorized geography" wire:model="geography" required><option value="">Select geography</option>@foreach ($this->selectedGrant->geographies as $item)<option value="{{ $item }}">{{ $item }}</option>@endforeach</x-ui.select>
                    </div>
                    @endif
                    <x-ui.input id="lake-provenance" label="Provenance URL (optional)" type="url" wire:model="provenanceUri" />
                    <x-ui.textarea id="lake-fields" label="Field descriptions (optional JSON list)" wire:model="fieldDescriptions" />
                     <x-ui.input id="lake-file" label="Source file" type="file" accept=".csv,.json,.xlsx,.pdf" wire:model="file" required hint="PDFs are preserved unchanged; table extraction is a separate Data processing operation." />
                     <p wire:loading wire:target="file" class="text-sm text-muted">Uploading file...</p>
                     <p wire:loading wire:target="save" role="status" class="text-sm text-muted">Collecting source data...</p>
                     <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="file,save">Collect source</x-ui.button>
                     @endif
                 @endif
            </form>
        @endif
    </x-ui.panel>
</div>
