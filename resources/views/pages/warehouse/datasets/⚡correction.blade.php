<?php

use App\Enums\SourceIngestionPipelineStatus;
use App\Models\SourceSubmission;
use App\Models\WarehouseDatasetVersion;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use WithFileUploads;

    #[Locked]
    public int $corrects;
    public ?int $grantId = null;
    public ?int $pipelineId = null;
    public string $concept = '';
    public string $period = '';
    public string $geography = '';
    public string $provenanceUri = '';
    public string $fieldDescriptions = '';
    public $file = null;

    public function mount(int $corrects): void
    {
        $this->corrects = $corrects;
        $version = $this->correction;
        $this->grantId = $version->source_authorization_grant_id;
        $this->concept = $version->authorized_scope['concept'] ?? '';
        $this->period = $version->authorized_scope['period'] ?? '';
        $this->geography = $version->authorized_scope['geography'] ?? '';
        $this->fieldDescriptions = json_encode($version->pipeline_manifest['field_descriptions'] ?? [], JSON_THROW_ON_ERROR);
    }

    #[Computed]
    public function correction(): WarehouseDatasetVersion
    {
        $service = app(WarehouseCollectionService::class);
        $version = $service->view(auth()->user(), WarehouseDatasetVersion::findOrFail($this->corrects));
        abort_unless($service->canCollectCorrection(auth()->user(), $version), 403);

        return $version;
    }

    #[Computed]
    public function grants(): \Illuminate\Support\Collection
    {
        return app(WarehouseCollectionService::class)->availableGrants(auth()->user())
            ->where('data_source_id', $this->correction->edition->series->data_source_id)->values();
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
        $this->reset('pipelineId', 'file');
    }

    public function updatedPipelineId(): void
    {
        $this->reset('file');
    }

    public function save(WarehouseCollectionService $warehouse): void
    {
        $this->authorize('create', SourceSubmission::class);
        $this->validate(['grantId' => ['required', 'integer'], 'pipelineId' => ['required', 'integer']]);
        if ($this->selectedGrant === null) {
            throw ValidationException::withMessages(['grantId' => 'Select an authorized grant for this source.']);
        }
        $descriptions = json_decode($this->fieldDescriptions, true);
        if (! is_array($descriptions) || ! array_is_list($descriptions)) {
            throw ValidationException::withMessages(['fieldDescriptions' => 'Enter a JSON list of field descriptions.']);
        }
        $scope = $this->correction->source_authorization_grant_id === null
            ? ['concept' => $this->concept, 'period' => $this->period, 'geography' => $this->geography]
            : $this->correction->authorized_scope;
        $version = $warehouse->collect(auth()->user(), [
            'grant_id' => $this->grantId, 'pipeline_id' => $this->pipelineId,
            'series_name' => $this->correction->edition->series->name, 'coverage' => $this->correction->edition->coverage,
            'concept' => $scope['concept'] ?? null, 'period' => $scope['period'] ?? null, 'geography' => $scope['geography'] ?? null,
            'provenance_uri' => $this->provenanceUri ?: null, 'field_descriptions' => $descriptions,
        ], $this->file);

        $this->redirectRoute('warehouse.datasets.show', $version);
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data lake', 'url' => route('warehouse.datasets.index')], ['label' => 'Collect correction']]" />
    <x-layout.page-header eyebrow="Data lake" title="Collect a correction" description="Create a new version without changing earlier source material or processing results." />
    @if ($errors->any())<x-ui.alert variant="danger" title="Correction needs attention"><ul class="list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>@endif
    <x-ui.panel title="Correction details">
        <p class="mb-4 text-sm text-muted">New version of {{ $this->correction->edition->series->name }} · {{ $this->correction->edition->coverage }} · {{ $this->correction->edition->series->dataSource->name }}</p>
        @if ($this->grants->isEmpty())
            <x-ui.empty-state title="No authorized collection pipeline" description="Ask a source manager for an active grant and pipeline for this source." icon="sources" />
        @else
            <form wire:submit="save" class="space-y-4">
                <x-ui.select id="correction-grant" label="Source authorization" wire:model.live="grantId" required><option value="">Select authorization</option>@foreach ($this->grants as $grant)<option value="{{ $grant->id }}">{{ $grant->name }}</option>@endforeach</x-ui.select>
                @if ($this->selectedGrant)
                    <x-ui.select id="correction-pipeline" label="Collection pipeline" wire:model.live="pipelineId" required><option value="">Select a pipeline</option>@foreach ($this->pipelines as $pipeline)<option value="{{ $pipeline->id }}">{{ $pipeline->name }} · {{ $pipeline->version }}</option>@endforeach</x-ui.select>
                @endif
                @if ($this->pipelines->firstWhere('id', $pipelineId))
                    @php($pipeline = $this->pipelines->firstWhere('id', $pipelineId))
                    @if ($this->correction->source_authorization_grant_id === null && ! $this->selectedGrant->source_wide)
                    <div class="grid gap-4 sm:grid-cols-3">
                        <x-ui.select id="correction-concept" label="Authorized concept" wire:model="concept" required><option value="">Select concept</option>@foreach ($this->selectedGrant->concepts as $item)<option value="{{ $item }}">{{ $item }}</option>@endforeach</x-ui.select>
                        <x-ui.select id="correction-period" label="Authorized period" wire:model="period" required><option value="">Select period</option>@foreach ($this->selectedGrant->periods as $item)<option value="{{ $item }}">{{ $item }}</option>@endforeach</x-ui.select>
                        <x-ui.select id="correction-geography" label="Authorized geography" wire:model="geography" required><option value="">Select geography</option>@foreach ($this->selectedGrant->geographies as $item)<option value="{{ $item }}">{{ $item }}</option>@endforeach</x-ui.select>
                    </div>
                    @else
                        <p class="text-sm text-muted">The correction retains the original authorization scope.</p>
                    @endif
                    <x-ui.input id="correction-provenance" label="Provenance URL (optional)" type="url" wire:model="provenanceUri" />
                    <x-ui.textarea id="correction-fields" label="Field descriptions (JSON list)" wire:model="fieldDescriptions" hint="Describe corrected source columns so they can be processed." />
                    @if (! in_array($pipeline->steps->first()?->adapter_key, ['api_pull', 'sftp_pickup'], true))
                        <x-ui.input id="correction-file" label="Source file" type="file" wire:model="file" required />
                        <p wire:loading wire:target="file" class="text-sm text-muted">Uploading file...</p>
                    @endif
                    <p wire:loading wire:target="save" role="status" class="text-sm text-muted">Collecting correction...</p>
                    <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="file,save">Collect correction</x-ui.button>
                @endif
            </form>
        @endif
    </x-ui.panel>
</div>
