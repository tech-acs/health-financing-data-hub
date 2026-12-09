<?php

use App\Models\SourceSubmission;
use App\Models\WarehouseDatasetVersion;
use App\Services\Warehouse\WarehouseCollectionService;
use App\Services\Processing\ProcessingWorkflowService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    public ?int $versionId = null;
    public ?string $message = null;
    #[Locked]
    public bool $previewOpen = false;

    private WarehouseCollectionService $warehouse;
    private ProcessingWorkflowService $processing;

    public function boot(WarehouseCollectionService $warehouse, ProcessingWorkflowService $processing): void
    {
        $this->warehouse = $warehouse;
        $this->processing = $processing;
    }

    public function mount(?int $version = null): void
    {
        $this->versionId = $version;
    }

    #[Computed]
    public function selectedVersion(): ?WarehouseDatasetVersion
    {
        return $this->versionId === null ? null : $this->warehouse->view(auth()->user(), WarehouseDatasetVersion::findOrFail($this->versionId));
    }

    public function chooseCurrent(int $versionId): void
    {
        $version = $this->warehouse->view(auth()->user(), WarehouseDatasetVersion::findOrFail($versionId));
        $this->warehouse->selectCurrent(auth()->user(), $version->edition, $version);
        $this->message = 'Current version selected explicitly.';
    }

    #[Computed]
    public function dependentRuns(): \Illuminate\Support\Collection
    {
        return $this->selectedVersion ? $this->processing->dependentRuns(auth()->user(), $this->selectedVersion) : collect();
    }

    /** @return array{rows: array<int, array<string, mixed>>, reason: ?string} */
    #[Computed]
    public function previewSample(): array
    {
        abort_if($this->selectedVersion === null, 404);

        return $this->warehouse->previewSample(auth()->user(), $this->selectedVersion);
    }

    public function openPreview(): void
    {
        $this->warehouse->view(auth()->user(), WarehouseDatasetVersion::findOrFail($this->versionId));
        $this->previewOpen = true;
    }

    public function closePreview(): void
    {
        $this->previewOpen = false;
        $this->dispatch('warehouse-preview-closed', target: 'warehouse-preview-detail');
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', SourceSubmission::class);

        return $this->view();
    }
};
?>

<div class="space-y-6" x-on:warehouse-preview-closed.window="$nextTick(() => document.getElementById($event.detail.target)?.focus())">
    <x-layout.breadcrumbs :items="[['label' => 'Collected datasets', 'url' => route('warehouse.datasets.index')], ['label' => 'Version detail']]" />
    <x-layout.page-header eyebrow="Data lake" title="Dataset version" description="Inspect the preserved source and processing runs using this version." />
    @if (session('collection_outcome'))<x-ui.alert variant="info" :title="str_starts_with(session('collection_outcome'), 'No new') ? 'No new data' : 'Collection outcome'">{{ session('collection_outcome') }}</x-ui.alert>@endif
    @if ($message)<x-ui.alert variant="success" title="Collection updated">{{ $message }}</x-ui.alert>@endif
    @if ($errors->any())
        <x-ui.alert variant="danger" title="Collection needs attention">
            <ul class="list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </x-ui.alert>
    @endif
    @if ($this->selectedVersion)
        @php($version = $this->selectedVersion)
        <x-ui.panel :title="$version->edition->series->name" :description="$version->edition->coverage.' · Edition version v'.$version->version_number.' · '.$version->edition->series->dataSource->name">
            <div class="flex flex-wrap items-center gap-3 text-sm text-muted">
                @if ($version->edition->current_version_id === $version->id)<x-ui.badge variant="info">Current selection</x-ui.badge>@endif
                <span>{{ $version->format }} · Collected {{ $version->created_at->format('j M Y') }}</span>
            </div>
            <div class="mt-4 flex flex-wrap gap-2">
                <x-ui.button id="warehouse-preview-detail" type="button" variant="secondary" wire:click="openPreview" wire:loading.attr="disabled" wire:target="openPreview">Preview data</x-ui.button>
                @if ($version->getAttribute('audit_redacted') !== true)
                    <x-ui.button variant="secondary" :href="route('warehouse.datasets.download', $version->id)" :navigate="false" download>Download original</x-ui.button>
                @endif
                @if ($this->warehouse->canCollectCorrection(auth()->user(), $version))
                    <x-ui.button variant="secondary" :href="route('warehouse.datasets.correction', $version->id)">Collect a correction</x-ui.button>
                @endif
                @if (auth()->user()->hasRole('administrator') && auth()->user()->hasPermissionTo('manage:ingestion-pipelines') && in_array($version->status, ['READY', 'PRESERVED'], true) && $version->edition->current_version_id !== $version->id)
                    <x-ui.button type="button" wire:click="chooseCurrent({{ $version->id }})">Select as current</x-ui.button>
                @endif
            </div>
            <div class="mt-5 grid gap-3 border-t border-border pt-4 text-sm sm:grid-cols-2">
                <div><span class="font-semibold text-foreground">Version ID</span><p class="mt-1 text-muted">Version ID #{{ $version->id }}</p></div>
                <div><span class="font-semibold text-foreground">Original file</span><p class="mt-1 break-all text-muted">{{ $version->original_filename ?? 'Connector acquisition' }}</p></div>
                <div><span class="font-semibold text-foreground">Pipeline version</span><p class="mt-1 text-muted">{{ $version->pipeline_manifest['pipeline_version'] ?? 'Unknown' }}</p></div>
                 <div><span class="font-semibold text-foreground">Provenance</span><p class="mt-1 break-all text-muted">{{ $version->provenance_uri ?: 'Not supplied' }}</p></div>
                 @if ($version->pipeline_manifest['source_metadata'] ?? null)
                     <div><span class="font-semibold text-foreground">Source period type</span><p class="mt-1 text-muted">{{ str($version->pipeline_manifest['source_metadata']['period_type'])->replace('_', ' ')->headline() }} · {{ $version->pipeline_manifest['source_metadata']['period'] }}</p></div>
                     <div><span class="font-semibold text-foreground">Vintage</span><p class="mt-1 text-muted">{{ $version->pipeline_manifest['source_metadata']['vintage'] }}</p></div>
                     <div><span class="font-semibold text-foreground">Source extracted at</span><p class="mt-1 text-muted">{{ $version->pipeline_manifest['source_metadata']['extracted_at'] }}</p></div>
                 @endif
                 <div><span class="font-semibold text-foreground">SHA-256</span><p class="mt-1 break-all text-xs text-muted">{{ $version->checksum }}</p></div>
            </div>
            @foreach ($version->pipeline_manifest['field_descriptions'] ?? [] as $field)
                <p class="mt-2 text-sm text-muted">{{ $field['name'] }}: {{ $field['meaning'] }} @if (filled($field['unit'] ?? null)) · {{ $field['unit'] }} @endif @if (filled($field['currency'] ?? null)) · {{ $field['currency'] }} @endif</p>
            @endforeach
            @foreach ($version->findings ?? [] as $finding)
                <x-ui.alert variant="warning" title="Structural finding">{{ $finding }}</x-ui.alert>
            @endforeach
        </x-ui.panel>
        <x-ui.panel title="Processing runs using this version" description="See which runs used this exact dataset version. Collecting a correction does not change their results or start a new run.">
            @if ($this->dependentRuns->isEmpty())
                <p class="text-sm text-muted">No processing runs you can access have used this version yet.</p>
            @else
                <ul class="space-y-1" aria-label="Processing runs using this version">
                    @foreach ($this->dependentRuns as $run)
                        <li wire:key="warehouse-run-{{ $run->id }}"><a class="flex min-h-10 items-center px-2 text-sm text-primary underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" href="{{ route('processing.runs.show', $run) }}">Run #{{ $run->id }} · {{ str($run->status)->lower()->headline() }}</a></li>
                    @endforeach
                </ul>
            @endif
        </x-ui.panel>
        @if ($previewOpen)
            <x-warehouse.preview-modal :version="$version" :sample="$this->previewSample" />
        @endif
    @endif
</div>
