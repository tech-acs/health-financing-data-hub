<?php

use App\Models\SourceSubmission;
use App\Models\WarehouseDatasetVersion;
use App\Services\Warehouse\WarehouseCollectionService;
use App\Services\Processing\ProcessingWorkflowService;
use App\Services\Processing\BuiltInPipelineService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public ?int $versionId = null;
    public ?string $message = null;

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

    #[Computed]
    public function builtInRuns(): \Illuminate\Support\Collection
    {
        return $this->selectedVersion ? app(BuiltInPipelineService::class)->dependentRuns(auth()->user(), $this->selectedVersion) : collect();
    }

    #[Computed]
    public function canPrepareVersion(): bool
    {
        return $this->selectedVersion !== null && app(BuiltInPipelineService::class)->canUseInput(auth()->user(), $this->selectedVersion);
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', SourceSubmission::class);

        return $this->view();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data lake', 'url' => route('warehouse.datasets.index')], ['label' => $this->selectedVersion ? 'Version detail' : 'Datasets']]" />
    <x-layout.page-header eyebrow="Data lake" title="Dataset version" description="Inspect the preserved source and its processing history." />
    @if ($message)<x-ui.alert variant="success" title="Collection updated">{{ $message }}</x-ui.alert>@endif
    @if ($errors->any())
        <x-ui.alert variant="danger" title="Collection needs attention">
            <ul class="list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </x-ui.alert>
    @endif
    @if ($this->selectedVersion)
        @php($version = $this->selectedVersion)
        <x-ui.panel :title="$version->edition->series->name.' · '.$version->edition->coverage.' · v'.$version->version_number" description="Original source material is retained independently of processing.">
            <div class="flex flex-wrap items-center gap-3 text-sm text-muted">
                <x-ui.badge :variant="in_array($version->status, ['READY', 'PRESERVED'], true) ? 'success' : 'warning'">{{ str($version->status)->lower()->headline() }}</x-ui.badge>
                <span>{{ $version->edition->series->dataSource->name }} · {{ $version->format }}</span>
                <span class="min-w-0 break-all">SHA-256: {{ $version->checksum }}</span>
                <x-ui.button variant="secondary" :href="route('warehouse.datasets.download', $version->id)">Download original</x-ui.button>
                @if ($this->warehouse->canCollectCorrection(auth()->user(), $version))
                    <x-ui.button variant="secondary" :href="route('warehouse.datasets.correction', $version->id)">Collect a correction</x-ui.button>
                @endif
                @if (auth()->user()->hasRole('administrator') && auth()->user()->hasPermissionTo('manage:ingestion-pipelines') && in_array($version->status, ['READY', 'PRESERVED'], true) && $version->edition->current_version_id !== $version->id)
                    <x-ui.button type="button" wire:click="chooseCurrent({{ $version->id }})">Select as current</x-ui.button>
                @endif
            </div>
            <p class="mt-3 break-all text-xs text-muted">Provenance: {{ $version->provenance_uri ?: 'Not supplied' }} · Pipeline {{ $version->pipeline_manifest['pipeline_version'] ?? 'Unknown' }} · {{ $version->original_filename ?? 'Connector acquisition' }}</p>
            @foreach ($version->pipeline_manifest['field_descriptions'] ?? [] as $field)
                <p class="mt-2 text-sm text-muted">{{ $field['name'] }}: {{ $field['meaning'] }} @if (filled($field['unit'] ?? null)) · {{ $field['unit'] }} @endif @if (filled($field['currency'] ?? null)) · {{ $field['currency'] }} @endif</p>
            @endforeach
            @foreach ($version->findings ?? [] as $finding)
                <x-ui.alert variant="warning" title="Structural finding">{{ $finding }}</x-ui.alert>
            @endforeach
            <section class="mt-5 space-y-2" aria-label="Dependent processing runs">
                <h2 class="text-sm font-semibold text-foreground">Processing impact and history</h2>
                @if ($this->canPrepareVersion)
                    <p class="text-sm text-muted">Prepare this exact CSV version using the built-in provider register pipeline in Data processing.</p>
                    <x-ui.button variant="secondary" :href="route('processing.pipelines.index', ['version' => $version->id])">Prepare this version</x-ui.button>
                @else
                    <p class="text-sm text-muted">This version is not currently available for built-in processing. A compatible CSV and appropriate source access are required.</p>
                @endif
                @if ($this->dependentRuns->isEmpty() && $this->builtInRuns->isEmpty())<p class="text-sm text-muted">No accessible processing runs depend on this version. Collecting a correction does not start a run.</p>
                @else
                    <p class="text-sm text-muted">These runs used this exact version. Corrections do not alter their outputs or start new runs.</p>
                    @foreach ($this->dependentRuns as $run)<a class="flex min-h-10 items-center px-2 text-sm text-primary underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" href="{{ route('processing.runs.show', $run) }}" wire:key="warehouse-run-{{ $run->id }}">Run #{{ $run->id }} · {{ str($run->status)->lower()->headline() }}</a>@endforeach
                    @foreach ($this->builtInRuns as $run)<a class="flex min-h-10 items-center px-2 text-sm text-primary underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" href="{{ route('processing.pipelines.runs.show', $run) }}" wire:key="built-in-run-{{ $run->id }}">Run #{{ $run->id }} · {{ str($run->status)->lower()->headline() }}</a>@endforeach
                @endif
            </section>
            @if ($version->preview)
                <div class="mt-5 space-y-3">
                    <h2 class="text-sm font-semibold text-foreground">Parsing preview (first 10 rows)</h2>
                    @foreach ($version->preview as $row)
                        <dl class="grid gap-2 rounded border border-border bg-surface-muted p-3 text-sm sm:grid-cols-2 lg:grid-cols-3" wire:key="preview-{{ $loop->index }}">
                            @foreach ($row as $field => $value)
                                <div class="min-w-0"><dt class="text-xs font-semibold text-muted">{{ $field }}</dt><dd class="break-words text-foreground">{{ is_scalar($value) ? $value : json_encode($value) }}</dd></div>
                            @endforeach
                        </dl>
                    @endforeach
                </div>
            @else
                <x-ui.empty-state title="Original preserved without parsing" description="Download the original to inspect it. Parsing and structural validation happen in Data processing." icon="sources" />
            @endif
        </x-ui.panel>
    @endif
</div>
