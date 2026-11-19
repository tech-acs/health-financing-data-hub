<?php

use App\Models\SourceSubmission;
use App\Models\WarehouseDatasetVersion;
use App\Services\Warehouse\WarehouseCollectionService;
use App\Services\Processing\ProcessingWorkflowService;
use App\Services\Processing\BuiltInPipelineService;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use WithFileUploads;

    public $file = null;
    public ?int $grantId = null;
    public string $seriesName = '';
    public string $coverage = '';
    public string $concept = '';
    public string $period = '';
    public string $geography = '';
    public string $provenanceUri = '';
    public string $fieldDescriptions = '';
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
    public function grants()
    {
        return $this->warehouse->availableGrants(auth()->user());
    }

    #[Computed]
    public function versions()
    {
        return $this->warehouse->catalogue(auth()->user());
    }

    #[Computed]
    public function selectedVersion(): ?WarehouseDatasetVersion
    {
        return $this->versionId === null ? null : $this->warehouse->view(auth()->user(), WarehouseDatasetVersion::findOrFail($this->versionId));
    }

    public function collect(): void
    {
        $this->authorize('create', SourceSubmission::class);
        $descriptions = $this->fieldDescriptions === '' ? [] : json_decode($this->fieldDescriptions, true);
        if (! is_array($descriptions) || ! array_is_list($descriptions)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['fieldDescriptions' => 'Enter a JSON list of field descriptions.']);
        }
        $version = $this->warehouse->collect(auth()->user(), [
            'grant_id' => $this->grantId, 'series_name' => $this->seriesName,
            'coverage' => $this->coverage, 'concept' => $this->concept,
            'period' => $this->period, 'geography' => $this->geography,
            'provenance_uri' => $this->provenanceUri ?: null,
            'field_descriptions' => $descriptions,
        ], $this->file);
        $this->reset('file');
        $this->versionId = $version->id;
        $this->message = 'Source collected. Current selection has not changed.';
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
    <x-layout.page-header eyebrow="Data lake" title="Collected datasets" description="Preserved source editions and versions. Collection does not run processing or select a current version." />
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
                <x-ui.badge :variant="$version->status === 'READY' ? 'success' : 'warning'">{{ str($version->status)->lower()->headline() }}</x-ui.badge>
                <span>{{ $version->edition->series->dataSource->name }} · {{ $version->format }}</span>
                <span class="min-w-0 break-all">SHA-256: {{ $version->checksum }}</span>
                <x-ui.button variant="secondary" :href="route('warehouse.datasets.download', $version->id)">Download original</x-ui.button>
                @if ($this->warehouse->canCollectCorrection(auth()->user(), $version))
                    <x-ui.button variant="secondary" :href="route('warehouse.datasets.create', ['corrects' => $version->id])">Collect a correction</x-ui.button>
                @endif
                @if (auth()->user()->hasRole('administrator') && auth()->user()->hasPermissionTo('manage:ingestion-pipelines') && $version->status === 'READY' && $version->edition->current_version_id !== $version->id)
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
                <x-ui.empty-state title="No preview available" description="Download the original source to inspect its contents." icon="sources" />
            @endif
        </x-ui.panel>
    @endif
    <x-ui.button :href="route('warehouse.datasets.create')">Collect a source file</x-ui.button>
    <x-ui.panel title="Collect from an assigned source" description="Select your authorization grant. The assigned pipeline determines whether to upload a file or acquire one from a connector.">
        @if ($this->grants->isEmpty())
            <x-ui.empty-state title="No assigned sources" description="Ask a source manager for an active grant and collection pipeline." icon="sources" />
        @else
            <form wire:submit="collect" class="space-y-4">
                <x-ui.select id="warehouse-grant" label="Assigned source" wire:model.live="grantId" required>
                    <option value="">Select source</option>
                    @foreach ($this->grants as $grant)<option value="{{ $grant->id }}">{{ $grant->dataSource?->name }} · {{ $grant->name }}</option>@endforeach
                </x-ui.select>
                @php($selectedGrant = $this->grants->firstWhere('id', $grantId))
                @php($activePipeline = $selectedGrant?->dataSource?->ingestionPipelines->firstWhere('status', \App\Enums\SourceIngestionPipelineStatus::Active))
                @if ($activePipeline)
                    <p class="text-xs text-muted">Assigned pipeline: {{ $activePipeline->name }} · {{ $activePipeline->version }}</p>
                    @if ($activePipeline->steps->contains('adapter_key', 'aggregation'))<x-ui.alert variant="warning" title="Reconfiguration required">This pipeline includes semantic aggregation. Collection preserves the original, but a manager must move this step to Data Processing before readiness.</x-ui.alert>@endif
                @endif
                <div class="grid gap-4 sm:grid-cols-2"><x-ui.input id="warehouse-series" label="Dataset series" wire:model="seriesName" required /><x-ui.input id="warehouse-coverage" label="Edition coverage (for example March 2024)" wire:model="coverage" required /></div>
                <div class="grid gap-4 sm:grid-cols-3">
                    <x-ui.select id="warehouse-concept" label="Authorized concept" wire:model="concept" required><option value="">Select concept</option>@foreach ($selectedGrant?->concepts ?? [] as $item)<option value="{{ $item }}">{{ $item }}</option>@endforeach</x-ui.select>
                    <x-ui.select id="warehouse-period" label="Authorized period" wire:model="period" required><option value="">Select period</option>@foreach ($selectedGrant?->periods ?? [] as $item)<option value="{{ $item }}">{{ $item }}</option>@endforeach</x-ui.select>
                    <x-ui.select id="warehouse-geography" label="Authorized geography" wire:model="geography" required><option value="">Select geography</option>@foreach ($selectedGrant?->geographies ?? [] as $item)<option value="{{ $item }}">{{ $item }}</option>@endforeach</x-ui.select>
                </div>
                <x-ui.input id="warehouse-provenance" label="Provenance URL (optional)" type="url" wire:model="provenanceUri" />
                <x-ui.textarea id="warehouse-field-descriptions" label="Field descriptions (JSON list, required to process corrections)" wire:model="fieldDescriptions" hint='Record exact meaning, unit and currency for fields used in processing. Example: [{"name":"amount","meaning":"Budget allocation","unit":"thousands","currency":"ETB"}]. Corrections without descriptions remain preserved but cannot be processed.' />
                @if (! in_array($activePipeline?->steps->first()?->adapter_key, ['api_pull', 'sftp_pickup'], true))
                    <x-ui.input id="warehouse-file" label="Source file" type="file" wire:model="file" required />
                    <p wire:loading wire:target="file" class="text-sm text-muted">Uploading file...</p>
                @endif
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="collect"><span wire:loading.remove wire:target="collect">Collect source</span><span wire:loading wire:target="collect">Collecting...</span></x-ui.button>
                @error('file')<p class="text-sm text-danger" role="alert">{{ $message }}</p>@enderror
                @error('grant_id')<p class="text-sm text-danger" role="alert">{{ $message }}</p>@enderror
            </form>
        @endif
    </x-ui.panel>
    <x-ui.panel title="Dataset editions" description="Current versions are chosen explicitly; new collections do not replace them.">
        @if ($this->versions->isEmpty())
            <x-ui.empty-state title="No collected datasets yet" description="Run an assigned source pipeline to preserve its first edition." icon="sources" />
        @else
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($this->versions as $entry)
                    <a wire:key="warehouse-version-{{ $entry->id }}" href="{{ route('warehouse.datasets.show', $entry->id) }}" class="block rounded border border-border bg-surface p-4 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                        <span class="font-semibold text-foreground">{{ $entry->edition->series->name }} · {{ $entry->edition->coverage }}</span>
                        <span class="mt-1 block text-muted">v{{ $entry->version_number }} · {{ str($entry->status)->lower()->headline() }} @if ($entry->edition->current_version_id === $entry->id) · Current @endif</span>
                        <span class="mt-1 block text-xs text-muted">{{ $entry->edition->series->dataSource->name }}</span>
                    </a>
                @endforeach
            </div>
        @endif
    </x-ui.panel>
</div>
